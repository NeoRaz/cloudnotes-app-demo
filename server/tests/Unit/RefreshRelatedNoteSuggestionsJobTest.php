<?php

namespace Tests\Unit;

use App\Jobs\RefreshRelatedNoteSuggestionsJob;
use ReflectionClass;
use Tests\TestCase;

class RefreshRelatedNoteSuggestionsJobTest extends TestCase
{
    public function test_it_rejects_moderate_semantic_similarity_without_other_evidence(): void
    {
        $pair = $this->scorePair($this->note([1, 0]), $this->note([0.79, 0.613107]));

        $this->assertSame(0.0, $pair['score']);
    }

    public function test_it_rejects_even_strong_semantic_similarity_without_other_evidence(): void
    {
        $pair = $this->scorePair($this->note([1, 0]), $this->note([0.9, 0.43589]));

        $this->assertSame(0.0, $pair['score']);
    }

    public function test_it_keeps_metadata_backed_relationships_at_lower_similarity(): void
    {
        $pair = $this->scorePair(
            $this->note([1, 0], keywords: ['payment lifecycle']),
            $this->note([0.7, 0.714143], keywords: ['payment lifecycle'])
        );

        $this->assertGreaterThan(0.24, $pair['score']);
        $this->assertSame(['payment lifecycle'], $pair['shared_keywords']);
    }

    public function test_it_keeps_semantic_relationships_with_a_shared_identity_reference(): void
    {
        $pair = $this->scorePair(
            $this->note([0.85, 0.526783], title: 'REVEX Ownership'),
            $this->note([0.85, 0.526783], keywords: ['REVEX integration'])
        );

        $this->assertGreaterThan(0.24, $pair['score']);
        $this->assertStringContainsString('shared reference: revex', $pair['explanation']);
    }

    private function scorePair(array $left, array $right): array
    {
        $job = new RefreshRelatedNoteSuggestionsJob(1);
        $method = (new ReflectionClass($job))->getMethod('scorePair');
        $method->setAccessible(true);

        return $method->invoke($job, $left, $right);
    }

    private function note(array $embedding, array $topics = [], array $keywords = [], array $tags = [], string $title = ''): array
    {
        return [
            'title' => $title,
            'embedding' => $embedding,
            'topics' => $topics,
            'keywords' => $keywords,
            'tags' => $tags,
            'control_family' => '',
            'control_code' => '',
        ];
    }
}
