<?php

declare(strict_types=1);

namespace Tests\Feature\Addons\I18n;

use Tests\TestCase;

final class SwitchLocaleTest extends TestCase
{
    use LocalizedPages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->localizedPages();
    }

    public function test_the_choice_is_stored_and_the_visitor_lands_on_the_same_page_in_that_locale(): void
    {
        $this->from(url('/fixture/page?tab=2'))
            ->post(route('locale.update'), ['locale' => 'en_US'])
            ->assertRedirect(url('/en/fixture/page?tab=2'))
            ->assertSessionHas('locale', 'en_US');
    }

    public function test_the_visitor_goes_back_to_the_unprefixed_page_of_the_default_locale(): void
    {
        $this->from(url('/en/fixture/page'))
            ->post(route('locale.update'), ['locale' => 'cs_CZ'])
            ->assertRedirect(url('/fixture/page'))
            ->assertSessionHas('locale', 'cs_CZ');
    }

    public function test_a_page_outside_the_localized_routes_comes_back_in_the_stored_choice(): void
    {
        $this->from(url('/fixture/plain'))
            ->post(route('locale.update'), ['locale' => 'en_US'])
            ->assertRedirect(url('/fixture/plain'));

        $this->get('/fixture/plain')->assertSee('Test heading');
    }

    public function test_a_visitor_without_a_known_page_to_return_to_starts_at_the_root(): void
    {
        $this->post(route('locale.update'), ['locale' => 'en_US'])->assertRedirect('/');
        $this->from('https://elsewhere.example/fixture/page')
            ->post(route('locale.update'), ['locale' => 'en_US'])
            ->assertRedirect('/');

        foreach (['http://:80', '//'] as $invalid) {
            $this->withHeader('referer', $invalid)
                ->post(route('locale.update'), ['locale' => 'en_US'])
                ->assertRedirect('/');
        }
    }

    public function test_a_locale_that_is_not_listed_is_rejected(): void
    {
        $this->from(url('/fixture/page'))
            ->post(route('locale.update'), ['locale' => 'de_DE'])
            ->assertSessionHasErrors('locale')
            ->assertSessionMissing('locale');

        $this->postJson(route('locale.update'), ['locale' => 'en'])->assertUnprocessable()->assertJsonValidationErrors('locale');
        $this->postJson(route('locale.update'))->assertUnprocessable()->assertJsonValidationErrors('locale');
    }
}
