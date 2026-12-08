<?php

declare(strict_types=1);

namespace Tests\Feature\Addons\I18n;

use Tests\TestCase;

final class LocalizedRoutesTest extends TestCase
{
    use LocalizedPages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->localizedPages();
    }

    public function test_the_default_locale_has_no_prefix_and_keeps_the_route_name(): void
    {
        self::assertSame(url('/fixture/page'), route('fixture.page'));

        $this->get('/fixture/page')
            ->assertOk()
            ->assertSee('Zkušební nadpis')
            ->assertHeader('Content-Language', 'cs-CZ');
    }

    public function test_another_locale_has_its_url_segment_as_prefix_and_in_the_route_name(): void
    {
        self::assertSame(url('/en/fixture/page'), route('en.fixture.page'));

        $this->get('/en/fixture/page')
            ->assertOk()
            ->assertSee('Test heading')
            ->assertHeader('Content-Language', 'en-US');
    }

    public function test_a_locale_that_is_not_listed_is_not_found(): void
    {
        $this->get('/de/fixture/page')->assertNotFound();
    }

    public function test_the_prefix_of_a_locale_is_not_taken_by_a_route_with_a_parameter_in_its_first_segment(): void
    {
        $this->get('/en')->assertOk()->assertSee('Test heading');
        $this->get('/something')->assertOk()->assertSee('slug:something');
    }

    public function test_a_generated_url_keeps_the_locale_of_the_request(): void
    {
        $this->get('/fixture/link')->assertOk()->assertSee(url('/fixture/page'), false);
        $this->get('/en/fixture/link')->assertOk()->assertSee(url('/en/fixture/page'), false);
    }

    public function test_a_url_in_a_given_locale_and_a_route_outside_the_localized_routes(): void
    {
        self::assertSame(url('/en/fixture/page'), url()->localizedRoute('fixture.page', locale: 'en_US'));
        self::assertSame('/fixture/page', url()->localizedRoute('fixture.page', absolute: false, locale: 'cs_CZ'));
        self::assertSame(url('/fixture/plain'), url()->localizedRoute('fixture.plain', locale: 'en_US'));
    }

    public function test_the_name_prefix_of_a_group_around_the_localized_routes_stays_in_front(): void
    {
        self::assertSame(url('/en/fixture/account'), route('account.en.fixture.account'));
        self::assertSame(url('/en/fixture/account'), url()->localizedRoute('account.fixture.account', locale: 'en_US'));

        $this->from(url('/en/fixture/account'))->post(route('locale.update'), ['locale' => 'cs_CZ'])->assertRedirect(url('/fixture/account'));
        $this->from(url('/fixture/account'))->post(route('locale.update'), ['locale' => 'en_US'])->assertRedirect(url('/en/fixture/account'));
    }

    public function test_a_route_that_is_not_localized_answers_in_the_default_locale(): void
    {
        $this->get('/fixture/plain')->assertOk()->assertSee('Zkušební nadpis')->assertHeader('Content-Language', 'cs-CZ');
    }

    public function test_the_routes_can_be_cached(): void
    {
        $compiled = $this->app['router']->getRoutes()->compile();

        self::assertArrayHasKey('en.fixture.page', $compiled['attributes']);
        self::assertSame('en_US', $compiled['attributes']['en.fixture.page']['action']['locale']);
    }
}
