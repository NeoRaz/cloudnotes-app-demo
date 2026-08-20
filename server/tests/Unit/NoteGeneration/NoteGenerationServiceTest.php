<?php

namespace Tests\Unit\NoteGeneration;

use App\Services\NoteGeneration\NoteGenerationService;
use ReflectionClass;
use Tests\TestCase;

class NoteGenerationServiceTest extends TestCase
{
    public function test_source_block_heading_stays_with_its_content_when_packed(): void
    {
        $service = (new ReflectionClass(NoteGenerationService::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass($service))->getMethod('splitOversizedOutlineSection');
        $method->setAccessible(true);

        $section = implode("\n\n", [
            "Phase 2: Payments\n" . str_repeat('Payment allocation details. ', 240),
            "5. Memo and Payment Relationship Logic\n" . str_repeat('Memo workflow details. ', 90),
            "eBanker Pro Single Sign-On Integration\n" . str_repeat('Single sign-on details. ', 90),
        ]);

        $segments = $method->invoke($service, $section, [
            'phase 2: payments' => ['level' => 1, 'score' => 4],
            'ebanker pro single sign-on integration' => ['level' => 2, 'score' => 3],
        ]);

        $memoSegment = collect($segments)->first(
            fn (string $segment) => str_contains($segment, '5. Memo and Payment Relationship Logic')
        );

        $this->assertNotNull($memoSegment);
        $this->assertStringStartsWith('5. Memo and Payment Relationship Logic', trim($memoSegment));
        $this->assertStringNotContainsString('5. Memo and Payment Relationship Logic', $segments[0]);
    }
}
