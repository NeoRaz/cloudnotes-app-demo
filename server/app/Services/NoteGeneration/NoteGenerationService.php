<?php

namespace App\Services\NoteGeneration;

use App\Models\Note;
use App\Models\NoteGenerationBatch;
use App\Models\NoteGenerationDocument;
use App\Models\NoteGenerationDraft;
use App\Models\ProcessingTask;
use App\Models\Status;
use App\Jobs\ProcessNoteGenerationBatchJob;
use App\Services\AI\AiService;
use App\Services\Storage\FileStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class NoteGenerationService
{
    private const MAX_DRAFTS_PER_DOCUMENT = 40;
    private const TARGET_DRAFT_WORDS = 1200;
    private const MIN_SEGMENT_WORDS = 350;
    private const MIN_OUTLINE_SEGMENT_WORDS = 160;
    private const PLANNING_UNIT_WORDS = 450;
    private const MAX_SEMANTIC_SECTION_WORDS = 900;

    public function __construct(
        protected AiService $ai,
        protected FileStorageService $storage,
    ) {
    }

    public function latestBatchForUser(int $userId): ?NoteGenerationBatch
    {
        return NoteGenerationBatch::query()
            ->where('user_id', $userId)
            ->with(['documents', 'drafts' => fn ($query) => $query->orderBy('sort_order')])
            ->latest('id')
            ->first();
    }

    public function findBatchForUser(int $batchId, int $userId): ?NoteGenerationBatch
    {
        return NoteGenerationBatch::query()
            ->where('id', $batchId)
            ->where('user_id', $userId)
            ->with(['documents', 'drafts' => fn ($query) => $query->orderBy('sort_order')])
            ->first();
    }

    public function generateBatch(int $userId, array $files): NoteGenerationBatch
    {
        if (!config('services.ai.enabled')) {
            throw new \RuntimeException('AI features are disabled.');
        }

        $batch = NoteGenerationBatch::create([
            'user_id' => $userId,
            'status' => 'processing',
            'source_documents_count' => count($files),
            'draft_count' => 0,
            'approved_count' => 0,
            'error_count' => 0,
        ]);

        $storedPaths = [];

        try {
            foreach ($files as $file) {
                if (!$file instanceof UploadedFile) {
                    continue;
                }

                $storedPath = $this->storage->store($file, "note-generation/{$batch->id}");
                $storedPaths[] = $storedPath;

                NoteGenerationDocument::create([
                    'batch_id' => $batch->id,
                    'original_name' => $file->getClientOriginalName(),
                    'stored_path' => $storedPath,
                    'mime_type' => $file->getClientMimeType(),
                    'source_hash' => $file->getRealPath() ? hash_file('sha256', $file->getRealPath()) : null,
                ]);
            }
        } catch (\Throwable $e) {
            foreach ($storedPaths as $storedPath) {
                $this->storage->delete($storedPath);
            }

            $batch->delete();

            throw $e;
        }

        $documentCount = $batch->documents()->count();
        if ($documentCount === 0) {
            $batch->delete();

            throw new \RuntimeException('No valid documents were uploaded for note generation.');
        }

        $batch->update(['source_documents_count' => $documentCount]);

        $task = ProcessingTask::createTask([
            'user_id' => $userId,
            'type' => 'note_generation',
            'status' => 'queued',
            'progress' => 0,
            'message' => 'Queued note generation',
            'related_type' => 'batch',
            'related_id' => $batch->id,
            'batch_id' => $batch->id,
            'metadata' => [
                'documents' => $documentCount,
            ],
        ]);

        ProcessNoteGenerationBatchJob::dispatch($batch->id, $userId, $task->id);

        return $this->findBatchForUser($batch->id, $userId) ?? $batch->load(['documents', 'drafts']);
    }

    public function processBatch(int $batchId, int $userId, int $processingTaskId): void
    {
        $task = ProcessingTask::query()->find($processingTaskId);
        if (!$task) {
            throw new \RuntimeException('Processing task not found.');
        }

        $batch = NoteGenerationBatch::query()
            ->where('id', $batchId)
            ->where('user_id', $userId)
            ->firstOrFail();

        $task->markRunning('Starting document analysis', 5);

        $documents = $batch->documents()->orderBy('id')->get();
        if ($documents->isEmpty()) {
            $batch->update([
                'status' => 'failed',
                'error_count' => 1,
            ]);
            $task->markFailed('No uploaded documents were found for this generation batch.', [
                'batch_id' => $batch->id,
                'draft_count' => 0,
            ]);

            return;
        }

        $draftCount = 0;
        $errorCount = 0;

        foreach ($documents as $index => $document) {
            try {
                $task->updateProgress(10 + ($index * 20), "Extracting text from {$document->original_name}", [
                    'current_document' => $document->original_name,
                ]);

                $extraction = $this->extractPdfText($document->stored_path, $document->original_name);
                $text = $extraction['text'];
                if (trim($text) === '') {
                    throw new \RuntimeException('The uploaded PDF did not contain extractable text.');
                }

                $document->update([
                    'extracted_text' => $text,
                    'page_count' => $extraction['page_count'],
                    'extraction_error' => null,
                ]);

                $task->updateProgress(25 + ($index * 20), "Generating draft notes from {$document->original_name}", [
                    'current_document' => $document->original_name,
                    'extraction_method' => $extraction['method'],
                    'ocr_pages' => $extraction['ocr_pages'],
                ]);

                // Queue retries must replace their own preview data rather
                // than appending duplicate drafts for the same document.
                $this->clearRetryableDrafts($document);
                $drafts = $this->generateDraftsForDocument($userId, $document, $text, $index, $extraction['heading_candidates']);
                $draftCount += count($drafts);

                $task->updateProgress(60 + ($index * 10), "Generated " . count($drafts) . " draft(s) from {$document->original_name}", [
                    'current_document' => $document->original_name,
                    'drafts_generated' => $draftCount,
                ]);
            } catch (\Throwable $e) {
                $errorCount++;
                $document->update([
                    'extraction_error' => $e->getMessage(),
                ]);
                Log::warning("NoteGenerationService: document generation failed for batch #{$batch->id}", [
                    'error' => $e->getMessage(),
                    'file' => $document->original_name,
                ]);
                $task->updateProgress(75, "Partial issue with {$document->original_name}", [
                    'current_document' => $document->original_name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $pendingDraftCount = $batch->drafts()
            ->where('is_approved', false)
            ->where('is_rejected', false)
            ->count();

        $batch->update([
            'status' => $errorCount > 0 && $pendingDraftCount > 0 ? 'partial' : ($pendingDraftCount > 0 ? 'ready' : 'failed'),
            'draft_count' => $pendingDraftCount,
            'error_count' => $errorCount,
        ]);

        $taskMetadata = [
            'batch_id' => $batch->id,
            'draft_count' => $pendingDraftCount,
            'error_count' => $errorCount,
        ];

        if ($pendingDraftCount === 0) {
            $task->markFailed('No draft notes could be generated from the uploaded document.', $taskMetadata);

            return;
        }

        $task->markCompleted("Generated {$pendingDraftCount} draft note(s)", $taskMetadata);
    }

    private function clearRetryableDrafts(NoteGenerationDocument $document): void
    {
        NoteGenerationDraft::query()
            ->where('document_id', $document->id)
            ->where('is_approved', false)
            ->where('is_rejected', false)
            ->delete();
    }

    public function updateDraft(int $draftId, int $userId, array $data): NoteGenerationDraft
    {
        $draft = NoteGenerationDraft::query()
            ->where('id', $draftId)
            ->whereHas('batch', fn ($query) => $query->where('user_id', $userId))
            ->firstOrFail();

        if ($draft->is_rejected) {
            throw new \LogicException('Rejected drafts cannot be edited.');
        }

        $draft->update([
            'title' => $data['title'] ?? $draft->title,
            'description' => $data['description'] ?? $draft->description,
            'summary' => $data['summary'] ?? $draft->summary,
            'topics' => array_values($data['topics'] ?? $draft->topics ?? []),
            'keywords' => array_values($data['keywords'] ?? $draft->keywords ?? []),
            'tags' => array_values($data['tags'] ?? $draft->tags ?? []),
            'source_excerpt' => $data['source_excerpt'] ?? $draft->source_excerpt,
            'control_family' => $data['control_family'] ?? $draft->control_family,
            'control_code' => $data['control_code'] ?? $draft->control_code,
            'is_selected' => array_key_exists('is_selected', $data) ? (bool) $data['is_selected'] : $draft->is_selected,
            'confidence' => array_key_exists('confidence', $data) ? $data['confidence'] : $draft->confidence,
            'related_notes' => $data['related_notes'] ?? $draft->related_notes,
        ]);

        return $draft->fresh(['batch', 'document']);
    }

    public function approveDraft(int $draftId, int $userId): Note
    {
        return DB::transaction(function () use ($draftId, $userId) {
            $draft = NoteGenerationDraft::query()
                ->where('id', $draftId)
            ->whereHas('batch', fn ($query) => $query->where('user_id', $userId))
            ->firstOrFail();

            if ($draft->is_rejected) {
                throw new \LogicException('Rejected drafts cannot be approved.');
            }

            if ($draft->is_approved && $draft->approved_note_id) {
                return Note::query()->findOrFail($draft->approved_note_id);
            }

            $defaultStatusId = Status::query()->orderBy('id')->value('id');

            $note = Note::create([
                'title' => $draft->title,
                'description' => $draft->description ?? '',
                'user_id' => $userId,
                'status_id' => $defaultStatusId,
                'is_pinned' => false,
            ]);

            $draft->update([
                'approved_note_id' => $note->id,
                'is_approved' => true,
                'is_selected' => false,
            ]);

            NoteGenerationBatch::query()
                ->where('id', $draft->batch_id)
                ->increment('approved_count');

            return $note->load(['status']);
        });
    }

    public function rejectDraft(int $draftId, int $userId): NoteGenerationDraft
    {
        $draft = NoteGenerationDraft::query()
            ->where('id', $draftId)
            ->whereHas('batch', fn ($query) => $query->where('user_id', $userId))
            ->firstOrFail();

        if ($draft->is_approved) {
            throw new \LogicException('Approved drafts cannot be rejected.');
        }

        if (!$draft->is_rejected) {
            $draft->update([
                'is_rejected' => true,
                'is_selected' => false,
                'rejected_at' => now(),
            ]);
        }

        return $draft->fresh(['batch', 'document']);
    }

    public function approveSelected(int $batchId, int $userId, array $draftIds): array
    {
        $approved = [];

        foreach ($draftIds as $draftId) {
            $draft = NoteGenerationDraft::query()
                ->where('id', $draftId)
                ->where('batch_id', $batchId)
                ->where('is_rejected', false)
                ->whereHas('batch', fn ($query) => $query->where('user_id', $userId))
                ->first();

            if (!$draft || $draft->is_approved) {
                continue;
            }

            $approved[] = $this->approveDraft($draft->id, $userId);
        }

        return $approved;
    }

    public function rejectSelected(int $batchId, int $userId, array $draftIds): array
    {
        $rejected = [];

        foreach ($draftIds as $draftId) {
            $draft = NoteGenerationDraft::query()
                ->where('id', $draftId)
                ->where('batch_id', $batchId)
                ->where('is_approved', false)
                ->where('is_rejected', false)
                ->whereHas('batch', fn ($query) => $query->where('user_id', $userId))
                ->first();

            if (!$draft) {
                continue;
            }

            $rejected[] = $this->rejectDraft($draft->id, $userId);
        }

        return $rejected;
    }

    private function generateDraftsForDocument(int $userId, NoteGenerationDocument $document, string $text, int $sortSeed, array $headingCandidates = []): array
    {
        $segments = $this->semanticSegmentsForDocument($text, $headingCandidates);
        $saved = [];
        $segmentCount = count($segments);

        foreach ($segments as $offset => $plannedSegment) {
            $segment = $plannedSegment['content'];
            $titleInfo = $this->deriveSegmentTitle(
                $document->original_name,
                $segment,
                $offset,
                $segmentCount,
                $headingCandidates,
                $plannedSegment['title']
            );
            // A PDF heading is useful context, but it should not prevent the
            // LLM from proposing a clearer, source-grounded note title.
            $enrichment = $this->enrichSourceSegment($titleInfo['title'], $segment, $titleInfo['source'] !== 'ai_planned');
            $titleInfo = $this->resolveGeneratedTitle($titleInfo, $enrichment, $segment);
            $title = $titleInfo['title'];
            $relatedNotes = $this->buildRelatedNotesPreview($userId, $title, $segment);
            $control = $this->extractControlMetadata($title, $segment);

            $saved[] = NoteGenerationDraft::create([
                'batch_id' => $document->batch_id,
                'document_id' => $document->id,
                'source_document_name' => $document->original_name,
                'title' => $title,
                // The note body remains the extracted PDF text. AI only enriches metadata.
                'description' => $this->formatSourceTextForNote($segment),
                'summary' => $enrichment['summary'],
                'topics' => $enrichment['topics'],
                'keywords' => $enrichment['keywords'],
                'tags' => $enrichment['tags'],
                'related_notes' => $relatedNotes,
                'control_family' => $control['family'],
                'control_code' => $control['code'],
                'source_excerpt' => $this->truncateContent($segment, 1200),
                'confidence' => $enrichment['confidence'],
                'title_source' => $titleInfo['source'],
                'quality_status' => $enrichment['quality_status'],
                'quality_notes' => $enrichment['quality_notes'],
                'is_selected' => true,
                'is_approved' => false,
                'sort_order' => ($sortSeed * 100) + $offset,
            ]);
        }

        return $saved;
    }

    private function segmentDocumentText(string $text, array $headingCandidates = []): array
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        if ($text === '') {
            return [];
        }

        $wordCount = $this->countWords($text);
        if ($wordCount <= self::TARGET_DRAFT_WORDS) {
            return [$text];
        }

        // For very large documents, increase the target size instead of
        // discarding source text after the safety ceiling is reached.
        $targetWords = max(
            self::TARGET_DRAFT_WORDS,
            (int) ceil($wordCount / self::MAX_DRAFTS_PER_DOCUMENT)
        );
        $blocks = $this->splitAtSectionHeadings($text, $headingCandidates);
        if (count($blocks) < 2) {
            $blocks = array_values(array_filter(
                preg_split("/\n{2,}/", $text) ?: [],
                static fn ($paragraph) => trim($paragraph) !== ''
            ));
        }
        if (count($blocks) <= 1) {
            $blocks = $this->splitLongText($text, $targetWords);
        }

        $segments = [];
        $current = '';
        foreach ($blocks as $block) {
            foreach ($this->splitLongText($block, $targetWords) as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }

                $candidate = $current === '' ? $part : $current . "\n\n" . $part;
                if (
                    $current !== ''
                    && $this->countWords($candidate) > $targetWords
                    && count($segments) < self::MAX_DRAFTS_PER_DOCUMENT - 1
                ) {
                    $segments[] = $current;
                    $current = $part;
                    continue;
                }

                $current = $candidate;
            }
        }

        if ($current !== '') {
            $segments[] = $current;
        }

        if (count($segments) > 1 && $this->countWords(end($segments)) < self::MIN_SEGMENT_WORDS) {
            $lastSegment = array_pop($segments);
            $segments[array_key_last($segments)] .= "\n\n" . $lastSegment;
        }

        return $segments;
    }

    private function semanticSegmentsForDocument(string $text, array $headingCandidates): array
    {
        $outlineSegments = $this->outlineSegmentsForDocument($text, $headingCandidates);
        if (count($outlineSegments) > 1) {
            return $this->asPlannedSegments($outlineSegments);
        }

        $units = $this->buildPlanningUnits($text);
        if (count($units) <= 1) {
            return $this->asPlannedSegments($this->segmentDocumentText($text, $headingCandidates));
        }

        $segments = [];
        foreach (array_chunk($units, 12) as $window) {
            try {
                $plan = $this->ai->planSemanticSections($window, min(8, count($window)));
                $planned = $this->validateSemanticPlan($plan, $window);
                $segments = array_merge($segments, $planned ?: $this->asPlannedSegments($window));
            } catch (\Throwable $e) {
                Log::warning('NoteGenerationService: semantic planner unavailable', ['error' => $e->getMessage()]);
                $segments = array_merge($segments, $this->asPlannedSegments($window));
            }
        }

        return $this->mergeShortSegments($segments);
    }

    private function outlineSegmentsForDocument(string $text, array $headingCandidates): array
    {
        $headingMetadata = $this->headingMetadataLookup($headingCandidates);
        if ($headingMetadata === []) {
            return [];
        }

        $boundaryHeadings = $this->selectOutlineBoundaryHeadings(
            $headingMetadata,
            $this->countWords($text)
        );
        if ($boundaryHeadings === []) {
            return [];
        }

        $sections = $this->splitAtOutlineHeadings($text, $boundaryHeadings);
        if (count($sections) < 2) {
            return [];
        }

        // A document title and short introduction often precede the first
        // peer heading. Keep that context with the first real section.
        $preambleCandidate = $sections[0] . "\n\n" . $sections[1];
        if ($this->countWords($sections[0]) < self::MIN_SEGMENT_WORDS) {
            $sections[1] = $preambleCandidate;
            array_shift($sections);
        }

        $segments = [];
        foreach ($sections as $section) {
            $segments = array_merge(
                $segments,
                $this->splitOversizedOutlineSection($section, $headingMetadata)
            );
        }

        // Each parent outline section is deliberately kept separate. Small
        // child blocks may be packed below, but never across parent sections.
        return array_values(array_filter($segments, static fn ($segment) => trim($segment) !== ''));
    }

    private function headingMetadataLookup(array $headingCandidates): array
    {
        $headings = [];
        foreach ($headingCandidates as $candidate) {
            $text = trim((string) ($candidate['text'] ?? ''));
            $level = filter_var($candidate['level'] ?? null, FILTER_VALIDATE_INT);
            if ($text === '' || $level === false || $level < 1 || $level > 4) {
                continue;
            }

            $normalized = $this->normalizeHeading($text);
            $score = max(0, (int) ($candidate['score'] ?? 0));
            if (!isset($headings[$normalized]) || $level < $headings[$normalized]['level']) {
                $headings[$normalized] = ['level' => $level, 'score' => $score];
            }
        }

        return $headings;
    }

    private function selectOutlineBoundaryHeadings(array $headingMetadata, int $wordCount): array
    {
        $byLevel = [];
        foreach ($headingMetadata as $heading => $metadata) {
            if ($metadata['level'] <= 2) {
                $byLevel[$metadata['level']][$heading] = $metadata;
            }
        }
        ksort($byLevel);

        foreach ($byLevel as $headings) {
            $structural = array_filter($headings, fn (array $metadata, string $heading) =>
                $metadata['score'] >= 4 || $this->isStructuralOutlineHeading($heading),
                ARRAY_FILTER_USE_BOTH
            );
            if (count($structural) >= 2) {
                return array_fill_keys(array_keys($structural), true);
            }
        }

        // When visual hierarchy is genuinely sparse, unnumbered headings can
        // still define an outline. Reject dense, single-style heading lists.
        $maximumPeerHeadings = max(8, (int) ceil($wordCount / self::MIN_OUTLINE_SEGMENT_WORDS));
        foreach ($byLevel as $headings) {
            if (count($headings) >= 2 && count($headings) <= $maximumPeerHeadings) {
                return array_fill_keys(array_keys($headings), true);
            }
        }

        return [];
    }

    private function isStructuralOutlineHeading(string $heading): bool
    {
        return preg_match('/\b(?:phase|chapter|part|section|module|unit)\b/ui', $heading) === 1;
    }

    private function splitAtOutlineHeadings(string $text, array $boundaryHeadings): array
    {
        $sections = [];
        $current = [];

        foreach (explode("\n", $text) as $line) {
            if ($this->lineStartsOutlineHeading($line, $boundaryHeadings) && $current !== []) {
                $sections[] = trim(implode("\n", $current));
                $current = [];
            }

            $current[] = $line;
        }

        if ($current !== []) {
            $sections[] = trim(implode("\n", $current));
        }

        return array_values(array_filter($sections, static fn ($section) => $section !== ''));
    }

    private function lineStartsOutlineHeading(string $line, array $headings): bool
    {
        $normalized = $this->normalizeHeading($line);
        if (isset($headings[$normalized])) {
            return true;
        }

        if ($this->countWords($normalized) < 2 || mb_strlen($normalized) < 8) {
            return false;
        }

        foreach ($headings as $heading => $_) {
            if (str_starts_with($heading, $normalized)) {
                return true;
            }
        }

        return false;
    }

    private function splitOversizedOutlineSection(string $section, array $headingMetadata): array
    {
        if ($this->countWords($section) <= self::MAX_SEMANTIC_SECTION_WORDS) {
            return [$section];
        }

        // Create source blocks before applying the word-size limit. A selected
        // heading and the content below it must travel together into a draft.
        $sourceBlocks = $this->splitAtOutlineHeadings(
            $section,
            $this->sourceBlockHeadings($headingMetadata, $section)
        );
        if (count($sourceBlocks) > 1) {
            return $this->packSourceBlocks($sourceBlocks, self::MAX_SEMANTIC_SECTION_WORDS);
        }

        return $this->packSourceBlocks(
            preg_split('/\n{2,}/u', $section) ?: [$section],
            self::MAX_SEMANTIC_SECTION_WORDS
        );
    }

    private function sectionContainsOutlineHeading(string $section, string $heading): bool
    {
        $needle = [$heading => true];
        foreach (explode("\n", $section) as $line) {
            if ($this->lineStartsOutlineHeading($line, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function sourceBlockHeadings(array $headingMetadata, string $section): array
    {
        $headings = [];

        foreach ($headingMetadata as $heading => $metadata) {
            // PDF font analysis is not perfect, so require a reasonably
            // trustworthy candidate. Level 3 is retained for documents whose
            // meaningful sections sit below a broad chapter or phase heading.
            if (
                ($metadata['level'] === 2 && $metadata['score'] >= 1)
                || in_array($metadata['level'], [1, 3], true) && $metadata['score'] >= 3
            ) {
                $headings[$heading] = true;
            }
        }

        // Some PDFs expose a numbered heading as ordinary body text. Retain
        // those short, heading-shaped lines as a fallback source boundary.
        foreach (explode("\n", $section) as $line) {
            if ($this->isLikelySectionHeading($line)) {
                $headings[$this->normalizeHeading($line)] = true;
            }
        }

        return $headings;
    }

    private function normalizeTrailingHeadingBoundaries(array $segments, array $headingMetadata): array
    {
        $boundaryHeadings = array_filter(
            $headingMetadata,
            static fn (array $metadata) => $metadata['level'] <= 2
        );

        if ($boundaryHeadings === []) {
            return array_values(array_filter($segments, static fn ($segment) => trim($segment) !== ''));
        }

        for ($index = 0; $index < count($segments) - 1; $index++) {
            $current = trim($segments[$index]);
            $next = trim($segments[$index + 1]);
            if ($current === '' || $next === '') {
                continue;
            }

            $boundary = $this->trailingHeadingBoundary($current, $next, $boundaryHeadings);
            if ($boundary === null) {
                continue;
            }

            $segments[$index] = $boundary['before'];
            $segments[$index + 1] = $boundary['after'] . "\n\n" . $next;
        }

        return array_values(array_filter($segments, static fn ($segment) => trim($segment) !== ''));
    }

    private function trailingHeadingBoundary(string $current, string $next, array $boundaryHeadings): ?array
    {
        $lines = preg_split('/(?<=\n)/u', $current) ?: [$current];
        $candidates = [];

        foreach ($lines as $lineIndex => $line) {
            if ($lineIndex > 0 && $this->lineStartsOutlineHeading($line, $boundaryHeadings)) {
                $before = trim(implode('', array_slice($lines, 0, $lineIndex)));
                $after = trim(implode('', array_slice($lines, $lineIndex)));
                if (
                    $this->countWords($before) >= self::MIN_SEGMENT_WORDS
                    && $this->countWords($after) > 0
                    && $this->countWords($after . "\n\n" . $next) <= self::MAX_SEMANTIC_SECTION_WORDS
                ) {
                    $candidates[] = ['before' => $before, 'after' => $after];
                }
            }
        }

        // Prefer the earliest meaningful heading that fits. It keeps a full
        // child concept together instead of moving only its final sub-step.
        return $candidates[0] ?? null;
    }

    private function packSourceBlocks(array $blocks, int $targetWords): array
    {
        $segments = [];
        $current = '';

        foreach ($blocks as $block) {
            $block = trim((string) $block);
            if ($block === '') {
                continue;
            }

            // Never divide a source block while packing. This is what keeps a
            // heading, its explanation, and any numbered steps together.
            if ($this->countWords($block) > $targetWords) {
                if ($current !== '') {
                    $segments[] = $current;
                    $current = '';
                }

                foreach ($this->splitLongText($block, $targetWords) as $part) {
                    if (trim($part) !== '') {
                        $segments[] = trim($part);
                    }
                }

                continue;
            }

            $candidate = $current === '' ? $block : $current . "\n\n" . $block;
            if ($current !== '' && $this->countWords($candidate) > $targetWords) {
                $segments[] = $current;
                $current = $block;
                continue;
            }

            $current = $candidate;
        }

        if ($current !== '') {
            $segments[] = $current;
        }

        return $segments;
    }

    private function buildPlanningUnits(string $text): array
    {
        // Headings stay in the source text as context, but do not force draft
        // boundaries. Numbered headings can be chapters, subsections, or lists.
        $blocks = preg_split('/\n{2,}/u', $text) ?: [$text];
        $units = [];
        $current = '';
        foreach ($blocks as $block) {
            foreach ($this->splitLongText(trim($block), self::PLANNING_UNIT_WORDS) as $unit) {
                $unit = trim($unit);
                if ($unit === '') {
                    continue;
                }

                $candidate = $current === '' ? $unit : $current . "\n\n" . $unit;
                if ($current !== '' && $this->countWords($candidate) > self::PLANNING_UNIT_WORDS) {
                    $units[] = $current;
                    $current = $unit;
                    continue;
                }

                $current = $candidate;
            }
        }

        if ($current !== '') {
            $units[] = $current;
        }

        return $units;
    }

    private function asPlannedSegments(array $segments): array
    {
        return array_values(array_filter(array_map(
            static fn ($content) => ['content' => trim((string) $content), 'title' => null],
            $segments
        ), static fn (array $segment) => $segment['content'] !== ''));
    }

    private function validateSemanticPlan(array $plan, array $units): array
    {
        $expected = 0;
        $segments = [];
        foreach ($plan as $section) {
            $start = filter_var($section['start'] ?? null, FILTER_VALIDATE_INT);
            $end = filter_var($section['end'] ?? null, FILTER_VALIDATE_INT);
            if ($start !== $expected || $end === false || $end < $start || $end >= count($units)) {
                return [];
            }
            $segment = implode("\n\n", array_slice($units, $start, $end - $start + 1));
            if ($this->countWords($segment) > self::MAX_SEMANTIC_SECTION_WORDS) {
                return [];
            }
            $title = trim((string) ($section['title'] ?? ''));
            $segments[] = [
                'content' => $segment,
                'title' => $title !== '' ? $title : null,
            ];
            $expected = $end + 1;
        }
        return $expected === count($units) ? $segments : [];
    }

    private function mergeShortSegments(array $segments): array
    {
        $merged = [];

        foreach ($segments as $segment) {
            $content = trim((string) ($segment['content'] ?? ''));
            if ($content === '') {
                continue;
            }

            $lastIndex = array_key_last($merged);
            $candidate = $lastIndex === null ? '' : $merged[$lastIndex]['content'] . "\n\n" . $content;
            if (
                $lastIndex !== null
                && $this->countWords($content) < self::MIN_SEGMENT_WORDS
                && $this->countWords($candidate) <= self::MAX_SEMANTIC_SECTION_WORDS
            ) {
                $merged[$lastIndex]['content'] = $candidate;
                continue;
            }

            $merged[] = [
                'content' => $content,
                'title' => $segment['title'] ?? null,
            ];
        }

        return $merged;
    }

    private function splitAtSectionHeadings(string $text, array $headingCandidates): array
    {
        $sections = [];
        $current = [];
        $trustedHeadings = $this->trustedHeadingLookup($headingCandidates);

        foreach (explode("\n", $text) as $line) {
            if ($this->isTrustedSectionHeading($line, $trustedHeadings) && !empty($current)) {
                $sections[] = trim(implode("\n", $current));
                $current = [];
            }

            $current[] = $line;
        }

        if (!empty($current)) {
            $sections[] = trim(implode("\n", $current));
        }

        return array_values(array_filter($sections, static fn ($section) => $section !== ''));
    }

    private function splitLongText(string $text, int $targetWords): array
    {
        if ($this->countWords($text) <= $targetWords) {
            return [trim($text)];
        }

        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($text)) ?: [$text];
        $parts = [];
        $current = '';

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '') {
                continue;
            }

            $candidate = $current === '' ? $sentence : $current . ' ' . $sentence;
            if (
                $current !== ''
                && $this->countWords($candidate) > $targetWords
            ) {
                $parts[] = $current;
                $current = $sentence;
                continue;
            }

            $current = $candidate;
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    private function isLikelySectionHeading(string $line): bool
    {
        $line = trim(preg_replace('/\s+/', ' ', $line) ?? '');
        $wordCount = $this->countWords($line);
        if ($wordCount === 0 || $wordCount > 12 || mb_strlen($line) > 120 || str_ends_with($line, '.')) {
            return false;
        }

        if (preg_match('/^(?:\d+(?:\.\d+)*|[IVXLC]{1,6})[.)]?\s+\S+/i', $line)) {
            return true;
        }

        return false;
    }

    private function countWords(string $text): int
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);

        return count($matches[0]);
    }

    private function deriveSegmentTitle(
        string $documentName,
        string $segment,
        int $offset,
        int $segmentCount,
        array $headingCandidates,
        ?string $plannedTitle = null,
    ): array
    {
        $documentTitle = trim((string) pathinfo($documentName, PATHINFO_FILENAME));
        $documentTitle = $documentTitle !== '' ? $documentTitle : 'Extracted document';

        $plannedTitle = trim((string) $plannedTitle);
        if ($plannedTitle !== '' && $this->isValidSuggestedTitle($plannedTitle, $segment)) {
            return ['title' => $plannedTitle, 'source' => 'ai_planned'];
        }

        $trustedHeadings = $this->trustedHeadingTitleLookup($headingCandidates);
        foreach (array_slice(preg_split("/\R/", $segment) ?: [], 0, 8) as $line) {
            $line = trim(preg_replace('/\s+/', ' ', $line) ?? '');
            $sourceHeading = $this->matchingSourceHeadingTitle($line, $trustedHeadings);
            if ($sourceHeading !== null) {
                return ['title' => $sourceHeading, 'source' => 'source_heading'];
            }
            if ($this->isLikelySectionHeading($line)) {
                return ['title' => $line, 'source' => 'source_heading'];
            }
        }

        return [
            'title' => $segmentCount > 1 ? $documentTitle . ' - Part ' . ($offset + 1) : $documentTitle,
            'source' => 'fallback',
        ];
    }

    private function enrichSourceSegment(string $title, string $sourceText, bool $suggestTitle = false): array
    {
        try {
            $enrichment = $this->ai->enrichNote($title, $sourceText, $suggestTitle);

            return [
                'summary' => trim((string) ($enrichment['summary'] ?? '')),
                'topics' => $this->normalizeList($enrichment['topics'] ?? []),
                'keywords' => $this->normalizeList($enrichment['keywords'] ?? []),
                'tags' => $this->normalizeList($enrichment['tags'] ?? []),
                'suggested_title' => trim((string) ($enrichment['suggested_title'] ?? '')),
                'quality_status' => in_array($enrichment['quality_status'] ?? '', ['ready', 'needs_review', 'poor'], true) ? $enrichment['quality_status'] : 'needs_review',
                'quality_notes' => $this->normalizeList($enrichment['quality_notes'] ?? []),
                'confidence' => isset($enrichment['confidence']) ? max(0, min(1, (float) $enrichment['confidence'])) : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('NoteGenerationService: source segment enrichment failed', [
                'title' => $title,
                'error' => $e->getMessage(),
            ]);

            return [
                'summary' => '',
                'topics' => [],
                'keywords' => [],
                'tags' => ['needs-review'],
                'suggested_title' => '',
                'quality_status' => 'needs_review',
                'quality_notes' => ['AI metadata could not be generated automatically.'],
                'confidence' => null,
            ];
        }
    }

    private function resolveGeneratedTitle(array $titleInfo, array $enrichment, string $sourceText): array
    {
        if ($titleInfo['source'] === 'ai_planned') {
            return $titleInfo;
        }

        $suggested = trim((string) ($enrichment['suggested_title'] ?? ''));
        if ($this->isValidSuggestedTitle($suggested, $sourceText)) {
            return ['title' => $suggested, 'source' => 'ai_suggested'];
        }

        return $titleInfo;
    }

    private function isValidSuggestedTitle(string $title, string $sourceText): bool
    {
        if ($this->countWords($title) < 2 || $this->countWords($title) > 12 || mb_strlen($title) > 120) {
            return false;
        }

        if (preg_match('/\bpart\s*\d+\b/ui', $title) === 1) {
            return false;
        }

        $titleTokens = array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($title), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $sourceTokens = array_fill_keys(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($sourceText), -1, PREG_SPLIT_NO_EMPTY) ?: [], true);
        $matches = count(array_filter($titleTokens, static fn ($token) => isset($sourceTokens[$token])));

        return $matches >= min(2, count($titleTokens));
    }

    private function trustedHeadingLookup(array $headingCandidates): array
    {
        $trusted = [];
        foreach ($headingCandidates as $candidate) {
            $text = trim((string) ($candidate['text'] ?? ''));
            $score = (float) ($candidate['score'] ?? 0);
            if ($text !== '' && $score >= 3) {
                $trusted[$this->normalizeHeading($text)] = true;
            }
        }

        return $trusted;
    }

    private function trustedHeadingTitleLookup(array $headingCandidates): array
    {
        $trusted = [];
        foreach ($headingCandidates as $candidate) {
            $text = trim((string) ($candidate['text'] ?? ''));
            $score = (float) ($candidate['score'] ?? 0);
            if ($text !== '' && $score >= 3) {
                $trusted[$this->normalizeHeading($text)] = $text;
            }
        }

        return $trusted;
    }

    private function matchingSourceHeadingTitle(string $line, array $trustedHeadings): ?string
    {
        $normalized = $this->normalizeHeading($line);
        if (isset($trustedHeadings[$normalized])) {
            return $trustedHeadings[$normalized];
        }

        if ($this->countWords($normalized) < 2 || mb_strlen($normalized) < 8) {
            return null;
        }

        foreach ($trustedHeadings as $heading => $title) {
            if (str_starts_with($heading, $normalized)) {
                return $title;
            }
        }

        return null;
    }

    private function isTrustedSectionHeading(string $line, array $trustedHeadings): bool
    {
        $normalized = $this->normalizeHeading($line);
        return isset($trustedHeadings[$normalized]) || $this->isLikelySectionHeading($line);
    }

    private function normalizeHeading(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $text) ?? ''));
    }

    private function formatSourceTextForNote(string $sourceText): string
    {
        return nl2br(htmlspecialchars(trim($sourceText), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    private function buildRelatedNotesPreview(int $userId, string $title, string $description): array
    {
        try {
            $embedding = $this->ai->embed([$title . "\n\n" . $description])[0] ?? [];
        } catch (\Throwable $e) {
            Log::warning('NoteGenerationService: related note embedding failed', ['error' => $e->getMessage()]);
            return [];
        }

        if (empty($embedding)) {
            return [];
        }

        $vectorSql = 'ARRAY[' . implode(',', array_map(
            static fn ($value) => is_numeric($value) ? (string) $value : '0',
            $embedding
        )) . ']::vector';

        $rows = DB::connection('pgvector')->select("
            SELECT note_id, note_title, summary, topics, keywords, tags,
                   1 / (1 + (note_embedding <-> {$vectorSql})) AS similarity
            FROM note_insights
            WHERE user_id = ? AND note_embedding IS NOT NULL
            ORDER BY note_embedding <-> {$vectorSql}
            LIMIT 5
        ", [$userId]);

        return array_map(function ($row) {
            return [
                'note_id' => (int) $row->note_id,
                'title' => $row->note_title ?? 'Untitled note',
                'summary' => $row->summary ?? '',
                'score' => isset($row->similarity) ? round((float) $row->similarity, 6) : 0,
                'shared_topics' => $this->normalizeList($row->topics ?? []),
                'shared_keywords' => $this->normalizeList($row->keywords ?? []),
                'shared_tags' => $this->normalizeList($row->tags ?? []),
            ];
        }, $rows);
    }

    private function extractPdfText(string $storedPath, string $originalName): array
    {
        $disk = config('filesystems.default');
        if (!Storage::disk($disk)->exists($storedPath)) {
            throw new \RuntimeException('Uploaded document was not found in storage.');
        }

        $aiUrl = config('services.ai.url');
        $content = Storage::disk($disk)->get($storedPath);

        $response = Http::attach(
            'file',
            $content,
            $originalName
        )->post("{$aiUrl}/v1/extract-pdf");

        if ($response->failed()) {
            throw new \RuntimeException('PDF extraction failed: ' . $response->body());
        }

        return [
            'text' => trim((string) $response->json('text', '')),
            'page_count' => (int) $response->json('page_count', 0),
            'method' => (string) $response->json('method', 'unknown'),
            'ocr_pages' => array_values($response->json('ocr_pages', [])),
            'heading_candidates' => array_values(array_filter(
                $response->json('heading_candidates', []),
                static fn ($candidate) => is_array($candidate) && isset($candidate['text'])
            )),
        ];
    }

    private function extractControlMetadata(string $title, string $content): array
    {
        $candidate = trim($title . ' ' . $content);
        $controlCode = null;

        if (preg_match('/\b([A-Z]{2,})-(\d{1,3}(?:\([^)]+\))*)\b/', $candidate, $matches)) {
            $controlCode = strtoupper($matches[1] . '-' . $matches[2]);
        }

        $controlFamily = null;
        if ($controlCode !== null && preg_match('/^([A-Z]{2,})-/', $controlCode, $familyMatches)) {
            $controlFamily = strtoupper($familyMatches[1]);
        }

        return [
            'family' => $controlFamily,
            'code' => $controlCode,
        ];
    }

    private function truncateContent(string $content, int $limit = 20000): string
    {
        $content = trim($content);
        if (mb_strlen($content) <= $limit) {
            return $content;
        }

        return mb_substr($content, 0, $limit);
    }

    private function normalizeList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            } else {
                $value = array_filter(array_map('trim', explode(',', $value)));
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            $item = trim((string) $item);
            if ($item !== '' && !in_array($item, $result, true)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
