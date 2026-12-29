<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Mcp;

use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Model\Entry;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\AuditorBundle\History\HistoryPhraser;
use DH\AuditorBundle\Mcp\PhraserHistoryDescriber;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[Small]
final class PhraserHistoryDescriberTest extends KernelTestCase
{
    public function testLineWithThePhraseOfTheViewer(): void
    {
        $phraser = $this->phraser();
        $item = $this->item();

        $line = new PhraserHistoryDescriber($phraser, new Options())->describe($item);

        // the phrase of the viewer, with the change describers of the application ("retitled the post")
        $this->assertSame('2026-12-01 10:00:00 UTC · alice · '.$phraser->phrase($item), $line);
    }

    public function testHiddenUserNames(): void
    {
        $line = new PhraserHistoryDescriber($this->phraser(), new Options(exposeUsername: false))->describe($this->item());

        $this->assertStringStartsWith('2026-12-01 10:00:00 UTC · user #7 · ', $line);
        $this->assertStringNotContainsString('alice', $line);
    }

    public function testTheAgentIsToldWithoutTheNameOfItsUser(): void
    {
        $item = $this->item(['username' => 'alice', 'via' => ['type' => 'agent', 'label' => 'support']]);
        $line = new PhraserHistoryDescriber($this->phraser(), new Options(exposeUsername: false))->describe($item);

        $this->assertStringStartsWith('2026-12-01 10:00:00 UTC · Agent “support” (for user #7) · ', $line);
    }

    private function phraser(): HistoryPhraser
    {
        self::bootKernel();
        $phraser = self::getContainer()->get(HistoryPhraser::class);
        $this->assertInstanceOf(HistoryPhraser::class, $phraser);

        return $phraser;
    }

    /**
     * @param array<string, mixed> $blame
     */
    private function item(array $blame = ['username' => 'alice']): HistoryItem
    {
        $entry = Entry::fromArray([
            'id' => 1,
            'schema_version' => 2,
            'type' => 'update',
            'object_id' => '1',
            'transaction_id' => 'T1',
            'diffs' => json_encode(['source' => ['id' => '1', 'class' => Post::class, 'label' => 'Post #1', 'table' => 'post'], 'changes' => ['title' => ['old' => 'Hello', 'new' => 'Hello world']]], JSON_THROW_ON_ERROR),
            'blame_id' => '7',
            'blame' => json_encode($blame, JSON_THROW_ON_ERROR),
            'created_at' => new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
            'entity' => Post::class,
        ]);

        return new HistoryGrouper()->group([$entry])[0];
    }
}
