<?php

declare(strict_types=1);

namespace Tests\Feature\Addons\I18n;

use Tests\TestCase;

final class LocaleRedirectTest extends TestCase
{
    use LocalizedPages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->localizedPages();
    }

    public function test_the_root_goes_to_the_accept_language_match_when_it_is_not_the_default(): void
    {
        $this->get('/', ['Accept-Language' => 'de;q=0.9, en-GB;q=0.8, cs;q=0.1'])->assertRedirect(url('/en'));
    }

    public function test_the_root_stays_when_the_best_match_is_the_default_or_there_is_none(): void
    {
        $this->get('/', ['Accept-Language' => 'cs-CZ,en;q=0.5'])->assertOk()->assertSee('Zkušební nadpis');
        $this->get('/', ['Accept-Language' => 'de, fr;q=0.8'])->assertOk()->assertSee('Zkušební nadpis');
        // `q=0` refuses a language.
        $this->get('/', ['Accept-Language' => 'fr, en;q=0'])->assertOk()->assertSee('Zkušební nadpis');
        // Without the header; a test request carries `en-us` by default.
        $this->get('/', ['Accept-Language' => ''])->assertOk()->assertSee('Zkušební nadpis');
    }

    public function test_the_stored_choice_wins_over_accept_language(): void
    {
        $this->withSession(['locale' => 'en_US'])
            ->get('/', ['Accept-Language' => 'cs'])
            ->assertRedirect(url('/en'));

        $this->withSession(['locale' => 'cs_CZ'])
            ->get('/', ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertSee('Zkušební nadpis');
    }

    public function test_the_query_string_is_kept(): void
    {
        $this->get('/?utm_source=a&page=2', ['Accept-Language' => 'en'])->assertRedirect(url('/en?utm_source=a&page=2'));
    }

    public function test_a_url_that_names_its_locale_is_never_redirected(): void
    {
        $this->get('/en', ['Accept-Language' => 'cs'])->assertOk()->assertSee('Test heading');
        $this->withSession(['locale' => 'cs_CZ'])->get('/en/fixture/page')->assertOk()->assertSee('Test heading');
        $this->get('/fixture/page', ['Accept-Language' => 'en'])->assertOk()->assertSee('Zkušební nadpis');
    }

    public function test_a_page_outside_the_localized_routes_answers_in_the_stored_choice(): void
    {
        $this->withSession(['locale' => 'en_US'])->get('/fixture/plain')->assertOk()->assertSee('Test heading')->assertHeader('Content-Language', 'en-US');
        $this->withSession(['locale' => 'de_DE'])->get('/fixture/plain')->assertOk()->assertSee('Zkušební nadpis');
    }

    public function test_a_request_applies_its_own_locale_after_a_request_in_another_one(): void
    {
        $this->get('/en/fixture/page')->assertSee('Test heading');
        $this->get('/fixture/page')->assertSee('Zkušební nadpis');
        $this->get('/en/fixture/page')->assertSee('Test heading');
    }
}
