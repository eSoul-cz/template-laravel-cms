<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\Models\User;
use Filament\Facades\Filament;
use Filament\Livewire\Topbar;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;
use Tests\TestCase;

final class AdminPanelLanguageTest extends TestCase
{
    private string $default = 'en';

    private string $other = 'cs';

    protected function setUp(): void
    {
        // The panel builds its user menu from ADMIN_LOCALES when it boots.
        $_ENV['ADMIN_LOCALES'] = $_SERVER['ADMIN_LOCALES'] = $this->default . ',' . $this->other;

        parent::setUp();

        // APP_LOCALE of this test.
        App::setLocale($this->default);
    }

    protected function tearDown(): void
    {
        unset($_ENV['ADMIN_LOCALES'], $_SERVER['ADMIN_LOCALES']);

        parent::tearDown();
    }

    public function test_the_panel_runs_in_the_language_the_user_chose(): void
    {
        $this->actingAs($this->admin($this->other))
            ->get('/admin')
            ->assertOk()
            ->assertSee('lang="' . $this->other . '"', false);
    }

    public function test_a_user_without_a_choice_gets_the_application_language(): void
    {
        $this->actingAs($this->admin(null))
            ->get('/admin')
            ->assertOk()
            ->assertSee('lang="' . $this->default . '"', false);
    }

    public function test_a_language_the_project_no_longer_offers_is_ignored(): void
    {
        config(['admin.locales' => [$this->default]]);

        $this->actingAs($this->admin($this->other))
            ->get('/admin')
            ->assertOk()
            ->assertSee('lang="' . $this->default . '"', false);
    }

    public function test_the_user_menu_switches_the_language_and_keeps_it(): void
    {
        $admin = $this->admin(null);
        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');

        Livewire::test(Topbar::class)
            ->assertActionDoesNotExist('language_' . $this->default)
            ->callAction('language_' . $this->other)
            ->assertRedirect();

        self::assertSame($this->other, $admin->refresh()->locale);
        $this->get('/admin')->assertSee('lang="' . $this->other . '"', false);
    }

    private function admin(?string $locale): User
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $admin->forceFill(['locale' => $locale])->save();

        return $admin;
    }
}
