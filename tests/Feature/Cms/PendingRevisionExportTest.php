<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\CQRS\Command\Cms\CreateDraftPageCommand;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SampleContent;
use Tests\TestCase;

/**
 * The content export contract v2 does not see proposals: with pending revisions and draft pages in the database the export is
 * still byte for byte the committed golden export.
 */
final class PendingRevisionExportTest extends TestCase
{
    private const string GOLDEN = __DIR__ . '/../../Fixtures/content-export.golden.json';

    public function test_the_export_with_pending_revisions_and_draft_pages_is_the_golden_export(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $this->travelTo('2026-11-18 08:00:00');
        $site = SampleContent::create();
        $user = User::factory()->create();

        foreach (['home', 'about', 'thanks'] as $slug) {
            CommandBus::dispatch(new ProposePageRevisionCommand(
                Page::query()->where('slug', $slug)->firstOrFail()->id,
                ['title' => "Proposed {$slug}", 'description' => 'Proposed description', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Proposed body']]]],
                $user,
                'Claude',
            ));
        }

        CommandBus::dispatch(new CreateDraftPageCommand('Pricing', 'pricing', 'Our prices', [['type' => 'text', 'data' => ['body' => 'Prices']]], $user, 'Claude', $site->id));
        self::assertSame(3, PageRevision::query()->where('status', 'pending')->count());

        $export = QueryBus::execute(new ExportContentQuery($site->id));

        self::assertSame([], $export->problems);
        self::assertSame(
            (string) file_get_contents(self::GOLDEN),
            json_encode(['export' => $export->payload], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        );
    }
}
