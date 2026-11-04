<?php

namespace Tests\Feature;

use App\Jobs\IngestKnowledgeSourceJob;
use App\Jobs\ProcessInboundMessageJob;
use App\Models\AiChatbot;
use App\Models\AiChatbotLog;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowExecution;
use App\Models\FlowVersion;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmbeddingService;
use App\Services\Flow\FlowRunner;
use App\Services\RAGService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class KnowledgeBaseDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenantA;
    protected Tenant $tenantB;
    protected User $userA;
    protected User $userB;
    protected EmbeddingService $embeddingService;
    protected RAGService $ragService;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->tenantA = Tenant::create([
            'company_name' => 'Acme Quantum Corporation',
            'status' => 'active',
        ]);

        $this->userA = User::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Alice',
            'last_name' => 'Scientist',
            'email' => 'alice@acmequantum.com',
            'password' => bcrypt('Password123!'),
            'status' => 'active',
        ]);

        $this->tenantB = Tenant::create([
            'company_name' => 'Stark Industries',
            'status' => 'active',
        ]);

        $this->userB = User::create([
            'tenant_id' => $this->tenantB->id,
            'first_name' => 'Tony',
            'last_name' => 'Stark',
            'email' => 'tony@stark.com',
            'password' => bcrypt('Jarvis123!'),
            'status' => 'active',
        ]);

        $this->embeddingService = app(EmbeddingService::class);
        $this->ragService = app(RAGService::class);
    }

    /**
     * 1. Test creating Knowledge Base, listing with total_chunks, and strict tenant isolation.
     */
    public function test_knowledge_base_creation_listing_total_chunks_and_tenant_isolation(): void
    {
        // Tenant A creates a Knowledge Base
        $resA = $this->actingAs($this->userA)->postJson('/api/knowledge-bases', [
            'name' => 'Acme Quantum Product Docs',
            'description' => 'Comprehensive quantum computing manuals and FAQs',
        ]);

        $resA->assertStatus(201);
        $kbIdA = $resA->json('id');

        // Tenant B creates a Knowledge Base
        $resB = $this->actingAs($this->userB)->postJson('/api/knowledge-bases', [
            'name' => 'Arc Reactor Blueprints',
            'description' => 'Confidential clean energy specs',
        ]);

        $resB->assertStatus(201);
        $kbIdB = $resB->json('id');

        // Add QA source with chunks to Tenant A's KB
        $sourceA = KnowledgeSource::create([
            'knowledge_base_id' => $kbIdA,
            'source_type' => 'qa',
            'source_name' => 'Quantum FAQ',
            'source_metadata' => [
                'question' => 'What is the coherence time of the Q-Processor?',
                'answer' => 'The Q-Processor coherence time is 150 microseconds under cryogenic cooling at 15 millikelvin.'
            ],
            'status' => 'pending',
        ]);

        $job = new IngestKnowledgeSourceJob($sourceA->id);
        app()->call([$job, 'handle']);

        // Assert Tenant A listing returns sources_count, chunks_count, and total_chunks
        $listResA = $this->actingAs($this->userA)->getJson('/api/knowledge-bases');
        $listResA->assertStatus(200);
        $itemsA = $listResA->json();
        $this->assertCount(1, $itemsA);
        $this->assertEquals('Acme Quantum Product Docs', $itemsA[0]['name']);
        $this->assertEquals(1, $itemsA[0]['sources_count']);
        $this->assertGreaterThan(0, $itemsA[0]['total_chunks']);
        $this->assertEquals($itemsA[0]['chunks_count'], $itemsA[0]['total_chunks']);

        // Assert Tenant A cannot see Tenant B's KB
        $this->assertNotEquals('Arc Reactor Blueprints', $itemsA[0]['name']);

        // Assert Tenant A show endpoint returns sources with chunks_count
        $showResA = $this->actingAs($this->userA)->getJson("/api/knowledge-bases/{$kbIdA}");
        $showResA->assertStatus(200);
        $this->assertGreaterThan(0, $showResA->json('total_chunks'));
        $this->assertCount(1, $showResA->json('sources'));
        $this->assertGreaterThan(0, $showResA->json('sources.0.chunks_count'));

        // Assert Tenant A cannot access Tenant B's KB (404 Not Found)
        $unauthorizedShow = $this->actingAs($this->userA)->getJson("/api/knowledge-bases/{$kbIdB}");
        $unauthorizedShow->assertStatus(404);
    }

    /**
     * 2. Test ingestion of file sources: TXT, MD, CSV, JSON, DOCX.
     */
    public function test_ingestion_of_all_file_data_types(): void
    {
        $kb = KnowledgeBase::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Multi-Format Knowledge Vault',
        ]);

        // A. TXT File
        $txtContent = "WhatsOmni is an enterprise omni-channel customer communication platform. It integrates WhatsApp, Telegram, Instagram, and SMS into one unified shared inbox.";
        $txtFile = UploadedFile::fake()->createWithContent('platform_overview.txt', $txtContent);

        $resTxt = $this->actingAs($this->userA)->postJson("/api/knowledge-bases/{$kb->id}/sources", [
            'source_type' => 'file',
            'file' => $txtFile,
        ]);
        $resTxt->assertStatus(201);
        $sourceTxtId = $resTxt->json('id');
        (new IngestKnowledgeSourceJob($sourceTxtId))->handle($this->embeddingService, app(\App\Services\GoogleSheetsService::class));

        $sourceTxt = KnowledgeSource::find($sourceTxtId);
        $this->assertEquals('indexed', $sourceTxt->status);
        $this->assertGreaterThan(0, $sourceTxt->chunks()->count());
        $this->assertStringContainsString('omni-channel', $sourceTxt->chunks()->first()->content);

        // B. Markdown (.md) File
        $mdContent = "# Return Policy\n\nCustomers may return products within **30 days** of delivery for a 100% full refund.\n\nAll items must be in original condition.";
        $mdFile = UploadedFile::fake()->createWithContent('return_policy.md', $mdContent);

        $resMd = $this->actingAs($this->userA)->postJson("/api/knowledge-bases/{$kb->id}/sources", [
            'source_type' => 'file',
            'file' => $mdFile,
        ]);
        $resMd->assertStatus(201);
        $sourceMdId = $resMd->json('id');
        (new IngestKnowledgeSourceJob($sourceMdId))->handle($this->embeddingService, app(\App\Services\GoogleSheetsService::class));

        $sourceMd = KnowledgeSource::find($sourceMdId);
        $this->assertEquals('indexed', $sourceMd->status);
        $this->assertGreaterThan(0, $sourceMd->chunks()->count());

        // C. CSV File with Column Headers
        $csvContent = "Product Name,Category,Price,Warranty\nQuantum Desk,Furniture,850.00,5 Years\nPhoton Chair,Ergonomics,420.00,3 Years";
        $csvFile = UploadedFile::fake()->createWithContent('inventory.csv', $csvContent);

        $resCsv = $this->actingAs($this->userA)->postJson("/api/knowledge-bases/{$kb->id}/sources", [
            'source_type' => 'file',
            'file' => $csvFile,
        ]);
        $resCsv->assertStatus(201);
        $sourceCsvId = $resCsv->json('id');
        (new IngestKnowledgeSourceJob($sourceCsvId))->handle($this->embeddingService, app(\App\Services\GoogleSheetsService::class));

        $sourceCsv = KnowledgeSource::find($sourceCsvId);
        $this->assertEquals('indexed', $sourceCsv->status);
        $this->assertGreaterThan(0, $sourceCsv->chunks()->count());
        $this->assertStringContainsString('Product Name: Quantum Desk', $sourceCsv->chunks()->first()->content);

        // D. JSON File
        $jsonArray = [
            'support_hours' => 'Monday through Friday, 9:00 AM to 6:00 PM EST',
            'emergency_contact' => '+1-800-555-0199',
            'ticket_sla_hours' => 2,
        ];
        $jsonFile = UploadedFile::fake()->createWithContent('service_sla.json', json_encode($jsonArray));

        $resJson = $this->actingAs($this->userA)->postJson("/api/knowledge-bases/{$kb->id}/sources", [
            'source_type' => 'file',
            'file' => $jsonFile,
        ]);
        $resJson->assertStatus(201);
        $sourceJsonId = $resJson->json('id');
        (new IngestKnowledgeSourceJob($sourceJsonId))->handle($this->embeddingService, app(\App\Services\GoogleSheetsService::class));

        $sourceJson = KnowledgeSource::find($sourceJsonId);
        $this->assertEquals('indexed', $sourceJson->status);
        $this->assertGreaterThan(0, $sourceJson->chunks()->count());

        // E. DOCX File Generation & Ingestion
        if (class_exists('ZipArchive')) {
            $docxPath = Storage::disk('local')->path('knowledge_files/test_document.docx');
            @mkdir(dirname($docxPath), 0755, true);

            $zip = new ZipArchive();
            if ($zip->open($docxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                     . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                     . '<w:body>'
                     . '<w:p><w:r><w:t>Quantum Core Architecture Specification</w:t></w:r></w:p>'
                     . '<w:p><w:r><w:t>The system operates using 128 topological qubits with zero error propagation.</w:t></w:r></w:p>'
                     . '</w:body>'
                     . '</w:document>';
                $zip->addFromString('word/document.xml', $xml);
                $zip->close();

                $docxSource = KnowledgeSource::create([
                    'knowledge_base_id' => $kb->id,
                    'source_type' => 'file',
                    'source_name' => 'Quantum_Architecture.docx',
                    'source_metadata' => ['file_path' => 'knowledge_files/test_document.docx'],
                    'status' => 'pending',
                ]);

                (new IngestKnowledgeSourceJob($docxSource->id))->handle($this->embeddingService, app(\App\Services\GoogleSheetsService::class));
                $docxSource->refresh();
                $this->assertEquals('indexed', $docxSource->status);
                $this->assertGreaterThan(0, $docxSource->chunks()->count());
                $this->assertStringContainsString('topological qubits', $docxSource->chunks()->first()->content);
            }
        }
    }

    /**
     * 3. Test URL ingestion with script/style stripping and entity decoding.
     */
    public function test_url_ingestion_with_clean_html_sanitization(): void
    {
        $kb = KnowledgeBase::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Web Knowledge Ingestion',
        ]);

        $htmlBody = <<<HTML
        <!DOCTYPE html>
        <html>
        <head>
            <title>Acme Terms</title>
            <style>body { background: #000; font-size: 14px; } .hidden { display: none; }</style>
            <script>console.log("Tracking analytics script");</script>
        </head>
        <body>
            <header><nav>Home | Products | Contact Us</nav></header>
            <main>
                <h1>Global Shipping Policy</h1>
                <p>We provide worldwide express shipping via DHL Express within <strong>2 to 4 business days</strong>.</p>
                <p>Customs duties and import taxes are prepaid at checkout.</p>
            </main>
            <footer>Copyright 2026 Acme Corp. All rights reserved.</footer>
        </body>
        </html>
        HTML;

        Http::fake([
            'https://acmequantum.com/shipping-policy' => Http::response($htmlBody, 200, ['Content-Type' => 'text/html']),
        ]);

        $source = KnowledgeSource::create([
            'knowledge_base_id' => $kb->id,
            'source_type' => 'url',
            'source_name' => 'Shipping Policy Page',
            'source_metadata' => ['url' => 'https://acmequantum.com/shipping-policy'],
            'status' => 'pending',
        ]);

        (new IngestKnowledgeSourceJob($source->id))->handle($this->embeddingService, app(\App\Services\GoogleSheetsService::class));

        $source->refresh();
        $this->assertEquals('indexed', $source->status);
        $this->assertGreaterThan(0, $source->chunks()->count());

        $firstChunk = $source->chunks()->first()->content;
        // Verify HTML tags stripped
        $this->assertStringNotContainsString('<p>', $firstChunk);
        $this->assertStringNotContainsString('<script>', $firstChunk);
        $this->assertStringNotContainsString('Tracking analytics script', $firstChunk);
        $this->assertStringNotContainsString('background: #000', $firstChunk);
        // Verify real text preserved
        $this->assertStringContainsString('Global Shipping Policy', $firstChunk);
        $this->assertStringContainsString('2 to 4 business days', $firstChunk);
    }

    /**
     * 4. Test boundary-aware text chunking algorithm preserves sentence boundaries.
     */
    public function test_boundary_aware_chunking_preserves_sentence_boundaries(): void
    {
        $job = new IngestKnowledgeSourceJob(1);

        $sentence1 = "Quantum computing relies on qubits that can exist in superpositions of 0 and 1 states simultaneously. ";
        $sentence2 = "This allows quantum computers to calculate complex simulations exponentially faster than classical supercomputers. ";
        $sentence3 = "Fault-tolerant error correction algorithms are necessary to maintain stable computational coherence across multi-gate quantum circuits.";
        
        $longText = str_repeat($sentence1 . $sentence2 . $sentence3 . "\n\n", 5);

        $chunks = $job->chunkText($longText, 400, 50);

        $this->assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertNotEmpty($chunk);
            // Verify chunk ends on a punctuation or natural boundary rather than splitting mid-word
            $lastChar = mb_substr(trim($chunk), -1);
            $this->assertTrue(in_array($lastChar, ['.', '!', '?', "\n", '"', "'", '}']), "Chunk ended with character '{$lastChar}' instead of natural boundary.");
        }
    }

    /**
     * 5. Test semantic vector & hybrid search query matching across domains.
     */
    public function test_semantic_query_vector_and_hybrid_synonym_search(): void
    {
        $kb = KnowledgeBase::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Dental Care Knowledge Base',
        ]);

        $source = KnowledgeSource::create([
            'knowledge_base_id' => $kb->id,
            'source_type' => 'qa',
            'source_name' => 'Clinic Operating Hours & Location',
            'status' => 'indexed',
        ]);

        KnowledgeChunk::create([
            'knowledge_source_id' => $source->id,
            'chunk_index' => 0,
            'content' => 'Our dental clinic is located at 742 Evergreen Terrace, Springfield. Operating timings are Monday to Saturday from 8:00 AM to 7:00 PM.',
            'embedding' => $this->embeddingService->getEmbedding($this->tenantA->id, 'dental clinic address timings hours 742 Evergreen Terrace Springfield 8am 7pm'),
        ]);

        KnowledgeChunk::create([
            'knowledge_source_id' => $source->id,
            'chunk_index' => 1,
            'content' => 'Root canal treatments start at $450 with 0% interest monthly financing options available.',
            'embedding' => $this->embeddingService->getEmbedding($this->tenantA->id, 'root canal price cost financing plans'),
        ]);

        // Query testing synonym expansion ('address' -> 'location', 'where are you located')
        $res1 = $this->actingAs($this->userA)->postJson("/api/knowledge-bases/{$kb->id}/query", [
            'query' => 'Where is your clinic located and what is your address?',
            'limit' => 1,
        ]);

        $res1->assertStatus(200);
        $matches1 = $res1->json('matches');
        $this->assertCount(1, $matches1);
        $this->assertStringContainsString('742 Evergreen Terrace', $matches1[0]['content']);
        $this->assertGreaterThan(0.2, $matches1[0]['similarity']);

        // Query testing commercial pricing synonym ('cost' / 'fees' -> 'price')
        $res2 = $this->actingAs($this->userA)->postJson("/api/knowledge-bases/{$kb->id}/query", [
            'query' => 'What is the cost and fees for root canal treatment?',
            'limit' => 1,
        ]);

        $res2->assertStatus(200);
        $matches2 = $res2->json('matches');
        $this->assertCount(1, $matches2);
        $this->assertStringContainsString('$450', $matches2[0]['content']);
    }

    /**
     * 6. Test Chatbot RAG execution with Knowledge Base attached (resolves 0 chunks bug & tests prompt grounding).
     */
    public function test_chatbot_with_attached_knowledge_base_retrieves_chunks_and_injects_context(): void
    {
        $kb = KnowledgeBase::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Acme Quantum Store Guide',
        ]);

        $source = KnowledgeSource::create([
            'knowledge_base_id' => $kb->id,
            'source_type' => 'qa',
            'source_name' => 'Warranty Policy',
            'status' => 'indexed',
        ]);

        $chunk1 = KnowledgeChunk::create([
            'knowledge_source_id' => $source->id,
            'chunk_index' => 0,
            'content' => 'All Quantum Pro laptops come with a 3-year accidental damage warranty covering liquid spills and screen replacement.',
            'embedding' => $this->embeddingService->getEmbedding($this->tenantA->id, 'Quantum Pro laptops warranty accidental damage liquid screen'),
        ]);

        $chunk2 = KnowledgeChunk::create([
            'knowledge_source_id' => $source->id,
            'chunk_index' => 1,
            'content' => 'Standard shipping takes 3-5 business days. Express shipping delivers overnight for $25 flat rate.',
            'embedding' => $this->embeddingService->getEmbedding($this->tenantA->id, 'shipping delivery overnight rates'),
        ]);

        // Refresh KB to ensure chunks are calculated
        $kb->refresh();
        $this->assertEquals(2, $kb->total_chunks);

        // Create Chatbot linked to KB
        $bot = AiChatbot::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Quantum Tech Concierge',
            'knowledge_base_id' => $kb->id,
            'status' => 'active',
            'system_prompt' => 'You are the official Quantum Tech Concierge sales assistant.',
        ]);

        // Verify Chatbot API returns total_chunks on knowledge_base relation (Testing the 0 chunks fix)
        $botRes = $this->actingAs($this->userA)->getJson("/api/chatbot/{$bot->id}");
        $botRes->assertStatus(200);
        $this->assertNotNull($botRes->json('knowledge_base'));
        $this->assertEquals(2, $botRes->json('knowledge_base.total_chunks'));
        $this->assertEquals(2, $botRes->json('knowledge_base.chunks_count'));

        // Setup conversational inbound message
        $conn = ChannelConnection::create([
            'tenant_id' => $this->tenantA->id,
            'channel_type' => 'whatsapp',
            'name' => 'Official WhatsApp',
            'status' => 'connected',
            'credentials' => ['access_token' => 'mock_token', 'phone_number_id' => '123456'],
        ]);
        $bot->channels()->attach($conn->id);

        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Bruce',
            'phone' => '+15554443333',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenantA->id,
            'channel_connection_id' => $conn->id,
            'contact_id' => $contact->id,
            'external_chat_id' => '+15554443333',
            'status' => 'open',
            'ai_active' => true,
        ]);

        // Dispatch inbound message job with customer question
        ProcessInboundMessageJob::dispatchSync($conn->id, [
            'external_chat_id' => '+15554443333',
            'sender_identifier' => '+15554443333',
            'external_message_id' => 'msg_kb_rag_01',
            'body' => 'What is the warranty coverage for the Quantum Pro laptop screen and liquid damage?',
            'message_type' => 'text',
        ]);

        // Verify outbound message was created
        $outboundMsg = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->first();
        $this->assertNotNull($outboundMsg);

        // Verify AiChatbotLog contains matched RAG sources
        $chatLog = AiChatbotLog::where('ai_chatbot_id', $bot->id)->first();
        $this->assertNotNull($chatLog);
        $this->assertEquals('success', $chatLog->status);
        $this->assertNotEmpty($chatLog->rag_sources);
        $this->assertContains($chunk1->id, $chatLog->rag_sources);
    }

    /**
     * 7. Test Automation Flows rag_query node execution with Knowledge Base.
     */
    public function test_automation_flows_rag_query_node_execution(): void
    {
        $kb = KnowledgeBase::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Campus Admissions Handbook',
        ]);

        $source = KnowledgeSource::create([
            'knowledge_base_id' => $kb->id,
            'source_type' => 'qa',
            'source_name' => 'Scholarship Eligibility',
            'status' => 'indexed',
        ]);

        KnowledgeChunk::create([
            'knowledge_source_id' => $source->id,
            'chunk_index' => 0,
            'content' => 'The Presidential Excellence Scholarship covers 100% tuition for students maintaining a GPA above 3.85.',
            'embedding' => $this->embeddingService->getEmbedding($this->tenantA->id, 'Presidential Excellence Scholarship tuition GPA 3.85 eligibility'),
        ]);

        $flow = Flow::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Admissions RAG Flow',
            'trigger_type' => 'manual',
            'is_active' => true,
        ]);

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'created_by' => $this->userA->id,
            'status' => 'published',
            'definition' => [
                'nodes' => [
                    ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
                    [
                        'id' => 'rag_step',
                        'type' => 'rag_query',
                        'data' => [
                            'knowledge_base_id' => $kb->id,
                            'query' => 'What GPA is required for the Presidential Excellence Scholarship?',
                            'mode' => 'single',
                            'save_key' => 'admission_rag_answer',
                        ]
                    ]
                ],
                'edges' => [
                    ['source' => 'trigger_1', 'target' => 'rag_step'],
                ]
            ]
        ]);
        $flow->update(['current_published_version_id' => $version->id]);

        $contact = Contact::create([
            'tenant_id' => $this->tenantA->id,
            'first_name' => 'Edward',
            'email' => 'edward@student.edu',
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenantA->id,
            'flow_version_id' => $version->id,
            'contact_id' => $contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $flowRunner = app(FlowRunner::class);
        $flowRunner->execute($execution);

        $execution->refresh();
        $this->assertEquals('completed', $execution->status);
        $this->assertArrayHasKey('admission_rag_answer', $execution->context['variables']);
        $this->assertNotEmpty($execution->context['variables']['admission_rag_answer']);
    }

    /**
     * 8. Test reindexing source and cascading chunk cleanup on source deletion.
     */
    public function test_reindex_source_and_cascading_deletion(): void
    {
        $kb = KnowledgeBase::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Ephemeral KB',
        ]);

        $source = KnowledgeSource::create([
            'knowledge_base_id' => $kb->id,
            'source_type' => 'qa',
            'source_name' => 'Temp Policy',
            'source_metadata' => ['question' => 'Is remote work permitted?', 'answer' => 'Yes, up to 3 days per week.'],
            'status' => 'pending',
        ]);

        (new IngestKnowledgeSourceJob($source->id))->handle($this->embeddingService, app(\App\Services\GoogleSheetsService::class));
        $source->refresh();
        $this->assertEquals('indexed', $source->status);
        $this->assertGreaterThan(0, $source->chunks()->count());
        $chunkId = $source->chunks()->first()->id;

        // Reindex endpoint
        $reindexRes = $this->actingAs($this->userA)->postJson("/api/knowledge-bases/sources/{$source->id}/reindex");
        $reindexRes->assertStatus(200);
        $source->refresh();
        $this->assertTrue(in_array($source->status, ['pending', 'indexed']));
        $this->assertGreaterThan(0, $source->chunks()->count());

        // Delete source endpoint
        $deleteRes = $this->actingAs($this->userA)->deleteJson("/api/knowledge-bases/sources/{$source->id}");
        $deleteRes->assertStatus(200);

        // Assert cascading chunk deletion
        $this->assertDatabaseMissing('knowledge_sources', ['id' => $source->id]);
        $this->assertDatabaseMissing('knowledge_chunks', ['id' => $chunkId]);
    }
}
