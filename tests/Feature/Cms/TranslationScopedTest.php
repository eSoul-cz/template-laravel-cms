<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Domain\Cms\SiteMode;
use App\Infrastructure\Filament\Resources\Pages\PageResource;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\CreateSharedBlock;
use App\Infrastructure\Filament\Translations\Translations;
use App\Infrastructure\Filament\Translations\TranslationState;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InSiteMode;
use Tests\Support\PageFixtures;
use Tests\Support\Sites;
use Tests\TestCase;

/** The translation UX in the `scoped` site mode: a member sees nothing of the pages of another site (ADR-0011, ADR-0012). */
final class TranslationScopedTest extends TestCase
{
    use InSiteMode;

    #[Test]
    public function the_source_of_a_translation_on_another_site_is_not_shown(): void
    {
        $alpha = Sites::create('alpha', ['en', 'cs']);
        $beta = Sites::create('beta', ['en', 'cs']);
        $source = PageFixtures::page('about', 'Alpha only title', site: $alpha, blocks: [['type' => 'text', 'data' => ['body' => 'Alpha only text']]]);
        $czech = $this->translation($source, 'cs', $beta);
        $member = User::factory()->create();
        $member->sites()->attach($beta);

        $this->actingAs($member)->get("/admin/{$beta->key}/pages/{$czech->id}/edit")
            ->assertOk()
            ->assertDontSee('Alpha only title')
            ->assertDontSee('Alpha only text')
            ->assertDontSee('>Source<', false);
    }

    #[Test]
    public function the_source_on_the_same_site_is_shown(): void
    {
        $beta = Sites::create('beta', ['en', 'cs']);
        $source = PageFixtures::page('about', 'Beta title', site: $beta, blocks: [['type' => 'text', 'data' => ['body' => 'Beta text']]]);
        $czech = $this->translation($source, 'cs', $beta);
        $member = User::factory()->create();
        $member->sites()->attach($beta);

        $this->actingAs($member)->get("/admin/{$beta->key}/pages/{$czech->id}/edit")->assertOk()->assertSee('Beta title')->assertSee('Beta text');
    }

    #[Test]
    public function the_languages_column_does_not_count_pages_of_other_sites(): void
    {
        $alpha = Sites::create('alpha', ['en', 'cs']);
        $beta = Sites::create('beta', ['en', 'cs']);
        $source = PageFixtures::page('about', 'About', site: $beta);
        $this->translation($source, 'cs', $alpha);
        $member = User::factory()->create();
        $member->sites()->attach($beta);

        $this->actingAs($member)->get("/admin/{$beta->key}/pages")->assertOk()->assertSee('cs: falls back');
    }

    #[Test]
    public function a_translation_on_another_site_does_not_count_in_the_filter_either(): void
    {
        $alpha = Sites::create('alpha', ['en', 'cs']);
        $beta = Sites::create('beta', ['en', 'cs']);
        $source = PageFixtures::page('about', 'About', site: $beta);
        $this->translation($source, 'cs', $alpha);
        $member = User::factory()->create();
        $member->sites()->attach($beta);
        $this->actingAs($member);
        Filament::setTenant($beta);

        self::assertSame(TranslationState::FallsBack, Translations::of($source)->state('cs'));
        self::assertSame([$source->id], PageResource::needingTranslation(Page::query(), 'cs')->pluck('pages.id')->all());
    }

    #[Test]
    public function a_member_who_may_not_edit_a_shared_block_cannot_add_a_variant_of_it(): void
    {
        $alpha = Sites::create('alpha', ['en', 'cs']);
        $beta = Sites::create('beta', ['en', 'cs']);
        $block = SharedBlock::query()->create(['name' => 'Contact', 'locale' => 'en', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Call us.']]]]);
        $shared = [['type' => 'shared', 'data' => ['shared_block' => $block->translation_key]]];
        PageFixtures::page('contact', 'Contact', blocks: $shared, site: $alpha);
        PageFixtures::page('contact', 'Contact', blocks: $shared, site: $beta);
        $member = User::factory()->create();
        $member->sites()->attach($alpha);
        $url = "/admin/{$alpha->key}/shared-blocks/create?translate={$block->id}&language=cs";

        $this->actingAs($member)->get($url)->assertForbidden();

        // Allowed when the form is opened, refused when the editor lost the right before saving it.
        $member->sites()->attach($beta);
        $this->get($url)->assertOk();
        $form = Livewire::actingAs($member)->withQueryParams(['translate' => $block->id, 'language' => 'cs'])->test(CreateSharedBlock::class);
        $member->sites()->detach($beta);
        $form->call('create')->assertForbidden();

        self::assertSame(0, SharedBlock::query()->where('locale', 'cs')->count());
    }

    protected static function siteMode(): SiteMode
    {
        return SiteMode::Scoped;
    }

    private function translation(Page $source, string $locale, Site $site): Page
    {
        $translation = PageFixtures::page($source->slug, "Czech {$source->slug}", site: $site, locale: $locale);
        $translation->forceFill(['translation_key' => $source->translation_key])->saveQuietly();

        return $translation;
    }
}
