<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\Message;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

/** The CMS admin speaks the language its user picked, from the text catalog; problems follow it. */
final class AdminLanguageTest extends TestCase
{
    private const array NAVIGATION = [
        'admin.pages.navigationLabel',
        'admin.sharedBlocks.navigationLabel',
        'admin.sites.navigationLabel',
        'admin.siteSettings.navigationLabel',
        'admin.formSubmissions.navigationLabel',
        'admin.publish.navigationLabel',
        'admin.pendingChanges.navigationLabel',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(PublicMediaStore::MEDIA_DISK);
        config(['admin.locales' => ['en', 'cs']]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function languages(): iterable
    {
        yield 'Czech' => ['cs', 'en'];
        yield 'English' => ['en', 'cs'];
    }

    #[DataProvider('languages')]
    public function test_every_screen_renders_in_the_language_of_its_user(string $locale, string $other): void
    {
        SampleContent::create();
        $home = Page::query()->where('slug', 'home')->firstOrFail();
        $settings = Sites::main()->settingsFor('en');
        $navigation = $this->texts($locale, self::NAVIGATION);
        $foreign = array_diff($this->texts($other, self::NAVIGATION), $navigation);
        $this->actingAs($this->admin($locale));

        foreach (['/admin/pages', "/admin/pages/{$home->id}/edit", '/admin/pages/create', '/admin/shared-blocks', '/admin/sites', "/admin/site-settings/{$settings->id}/edit", '/admin/form-submissions', '/admin/publish', '/admin/pending-changes'] as $url) {
            $this->get($url)->assertOk()->assertSeeText($navigation)->assertDontSeeText($foreign);
        }
    }

    public function test_a_located_problem_is_rendered_whole_in_the_language_of_the_request(): void
    {
        $problem = new Message('problems.export.headingEmpty')->at(new Message('problems.where.pageBlock', ['at' => new Message('problems.where.page', ['slug' => 'about', 'locale' => 'cs']), 'index' => 3]));

        foreach (['cs', 'en'] as $locale) {
            App::setLocale($locale);
            $text = MessageText::render($problem);

            self::assertStringContainsString('about', $text);
            self::assertStringContainsString('3', $text);
            self::assertStringContainsString(langText('problems.export.headingEmpty'), $text);
        }

        App::setLocale('cs');
        $czech = MessageText::render($problem);
        App::setLocale('en');
        self::assertNotSame($czech, MessageText::render($problem));
    }

    private function admin(string $locale): User
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $admin->forceFill(['locale' => $locale])->save();

        return $admin;
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function texts(string $locale, array $keys): array
    {
        $previous = App::getLocale();
        App::setLocale($locale);
        $texts = array_map(static fn (string $key): string => langText($key), $keys);
        App::setLocale($previous);

        return $texts;
    }
}
