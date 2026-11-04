<?php

namespace App\Jobs;

use App\Models\KnowledgeSource;
use App\Models\KnowledgeChunk;
use App\Services\EmbeddingService;
use App\Services\GoogleSheetsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class IngestKnowledgeSourceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $sourceId;

    /**
     * Create a new job instance.
     */
    public function __construct(int $sourceId)
    {
        $this->sourceId = $sourceId;
    }

    /**
     * Execute the job.
     */
    public function handle(EmbeddingService $embeddingService, GoogleSheetsService $sheetsService): void
    {
        $source = KnowledgeSource::find($this->sourceId);
        if (!$source) {
            Log::error("IngestKnowledgeSourceJob: Source ID {$this->sourceId} not found.");
            return;
        }

        try {
            $source->update([
                'status' => 'indexing',
                'error_reason' => null
            ]);

            // Clear previous chunks
            $source->chunks()->delete();

            $text = '';
            $meta = $source->source_metadata ?: [];

            // 1. Read source data depending on type
            switch ($source->source_type) {
                case 'file':
                    $filePath = $meta['file_path'] ?? null;
                    $disk = 'local';
                    if ($filePath && Storage::disk('local')->exists($filePath)) {
                        $disk = 'local';
                    } elseif ($filePath && Storage::disk('public')->exists($filePath)) {
                        $disk = 'public';
                    } else {
                        throw new Exception("Source file not found at path: " . ($filePath ?: 'empty'));
                    }
                    
                    $fullPath = Storage::disk($disk)->path($filePath);
                    $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
                    
                    if ($extension === 'pdf') {
                        $parser = new \Smalot\PdfParser\Parser();
                        $pdf = $parser->parseFile($fullPath);
                        $text = $pdf->getText();
                    } elseif ($extension === 'docx') {
                        if (class_exists('ZipArchive')) {
                            $zip = new \ZipArchive();
                            if ($zip->open($fullPath) === true) {
                                $xml = $zip->getFromName('word/document.xml');
                                $zip->close();
                                if ($xml) {
                                    $xml = preg_replace('/<\/w:p>/i', "\n", $xml);
                                    $xml = preg_replace('/<w:br[^>]*>/i', "\n", $xml);
                                    $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
                                }
                            }
                        }
                        if (empty($text)) {
                            $text = Storage::disk($disk)->get($filePath);
                        }
                    } elseif ($extension === 'csv') {
                        $raw = Storage::disk($disk)->get($filePath);
                        $lines = array_filter(array_map('trim', explode("\n", $raw)));
                        $headers = [];
                        $formattedRows = [];
                        foreach ($lines as $i => $line) {
                            $row = str_getcsv($line);
                            if ($i === 0) {
                                $headers = $row;
                            } else {
                                $rowParts = [];
                                foreach ($row as $colIdx => $colVal) {
                                    $colHeader = $headers[$colIdx] ?? ("Column " . ($colIdx + 1));
                                    $colVal = trim((string)$colVal);
                                    if ($colVal !== '') {
                                        $rowParts[] = "{$colHeader}: {$colVal}";
                                    }
                                }
                                if (!empty($rowParts)) {
                                    $formattedRows[] = implode(' | ', $rowParts);
                                }
                            }
                        }
                        $text = !empty($formattedRows) ? implode("\n", $formattedRows) : $raw;
                    } elseif ($extension === 'json') {
                        $raw = Storage::disk($disk)->get($filePath);
                        $decoded = json_decode($raw, true);
                        if (is_array($decoded)) {
                            $text = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        } else {
                            $text = $raw;
                        }
                    } else {
                        $text = Storage::disk($disk)->get($filePath);
                    }
                    break;

                case 'url':
                    $url = $meta['url'] ?? null;
                    if (!$url) {
                        throw new Exception("URL configuration is missing.");
                    }
                    
                    \App\Services\Security\UrlSecurityValidator::assertSafeUrl($url);

                    $response = \App\Services\Security\UrlSecurityValidator::client(15)->get($url);
                    if (!$response->successful()) {
                        throw new Exception("HTTP request failed with status: " . $response->status());
                    }
                    $body = $response->body();
                    $cleanHtml = preg_replace('/<(script|style|noscript|svg|nav|header|footer)\b[^>]*>(.*?)<\/\1>/is', '', $body);
                    $cleanHtml = preg_replace('/<(\/p|br|hr|\/div|\/h[1-6]|\/li)>/i', "\n", $cleanHtml);
                    $rawText = html_entity_decode(strip_tags($cleanHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $rawText = preg_replace('/[ \t]+/', ' ', $rawText);
                    $text = preg_replace('/\n\s*\n+/', "\n\n", $rawText);
                    break;

                case 'qa':
                    $question = $meta['question'] ?? '';
                    $answer = $meta['answer'] ?? '';
                    if (empty($question) || empty($answer)) {
                        throw new Exception("Q&A Question or Answer cannot be empty.");
                    }
                    $text = "Question: {$question}\nAnswer: {$answer}";
                    break;

                case 'sheet':
                    $spreadsheetId = $meta['spreadsheet_id'] ?? null;
                    $sheetName = $meta['sheet_name'] ?? null;
                    if (!$spreadsheetId || !$sheetName) {
                        throw new Exception("Google Sheet spreadsheet_id or sheet_name is missing.");
                    }

                    $rows = $sheetsService->getSheetData(
                        $source->knowledgeBase->tenant_id,
                        $spreadsheetId,
                        $sheetName
                    );

                    if (empty($rows)) {
                        throw new Exception("Google Sheet returned no row data.");
                    }

                    $headers = $rows[0] ?? [];
                    $formattedRows = [];
                    foreach (array_slice($rows, 1) as $index => $row) {
                        $rowParts = [];
                        foreach ($row as $colIdx => $colVal) {
                            $h = $headers[$colIdx] ?? ("Column " . ($colIdx + 1));
                            $rowParts[] = "{$h}: " . trim((string)$colVal);
                        }
                        $formattedRows[] = implode(' | ', $rowParts);
                    }
                    $text = !empty($formattedRows) ? implode("\n", $formattedRows) : implode("\n", array_map(fn($r) => implode(' | ', $r), $rows));
                    break;

                default:
                    throw new Exception("Unsupported source type: " . $source->source_type);
            }

            $text = trim((string)$text);
            if (empty($text)) {
                throw new Exception("No readable text content could be extracted from this source.");
            }

            // 2. Boundary-aware chunk text
            $chunks = $this->chunkText($text, 800, 100);

            // 3. Generate embeddings and save chunks
            $tenantId = $source->knowledgeBase->tenant_id;
            foreach ($chunks as $index => $chunkContent) {
                if (empty(trim($chunkContent))) {
                    continue;
                }

                $vector = $embeddingService->getEmbedding($tenantId, $chunkContent);

                KnowledgeChunk::create([
                    'knowledge_source_id' => $source->id,
                    'chunk_index' => $index,
                    'content' => $chunkContent,
                    'embedding' => $vector
                ]);
            }

            $source->update([
                'status' => 'indexed'
            ]);

        } catch (Exception $e) {
            Log::error("Ingestion failed for source ID {$this->sourceId}: " . $e->getMessage());
            $source->update([
                'status' => 'failed',
                'error_reason' => $e->getMessage()
            ]);
        }
    }

    /**
     * Helper to split text into chunks on natural sentence, paragraph, and word boundaries with overlap.
     */
    public function chunkText(string $text, int $chunkSize = 800, int $overlap = 100): array
    {
        $text = trim($text);
        $textLength = mb_strlen($text);

        if ($textLength <= $chunkSize) {
            return !empty($text) ? [$text] : [];
        }

        $chunks = [];
        $start = 0;

        while ($start < $textLength) {
            $targetEnd = min($start + $chunkSize, $textLength);

            if ($targetEnd >= $textLength) {
                $chunk = trim(mb_substr($text, $start));
                if (!empty($chunk)) {
                    $chunks[] = $chunk;
                }
                break;
            }

            // Look for natural boundary in the final portion of the window (lookback 150 chars)
            $window = mb_substr($text, $start, $chunkSize);
            $lookbackStart = max(0, mb_strlen($window) - 150);
            $subToSearch = mb_substr($window, $lookbackStart);

            // 1. Try paragraph break
            $breakPos = mb_strrpos($subToSearch, "\n\n");
            if ($breakPos === false) {
                // 2. Try sentence boundary (. , ! , ? followed by space or newline)
                if (preg_match_all('/[\.\!\?][\s\n]+/u', $subToSearch, $matches, PREG_OFFSET_CAPTURE)) {
                    $lastMatch = end($matches[0]);
                    $breakPos = $lastMatch[1] + mb_strlen($lastMatch[0]);
                }
            }
            if ($breakPos === false) {
                // 3. Try single newline
                $breakPos = mb_strrpos($subToSearch, "\n");
            }
            if ($breakPos === false) {
                // 4. Try whitespace (space)
                $breakPos = mb_strrpos($subToSearch, " ");
            }

            if ($breakPos !== false && $breakPos > 0) {
                $actualLength = $lookbackStart + $breakPos;
            } else {
                $actualLength = $chunkSize;
            }

            $chunk = trim(mb_substr($text, $start, $actualLength));
            if (!empty($chunk)) {
                $chunks[] = $chunk;
            }

            $step = max(1, $actualLength - $overlap);
            $start += $step;
        }

        return $chunks;
    }
}
