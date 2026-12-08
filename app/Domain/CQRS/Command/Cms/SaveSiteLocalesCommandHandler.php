<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Domain\Cms\ContentLocale;
use App\Domain\Cms\InvalidSiteLocales;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(SaveSiteLocalesCommand::class)]
final readonly class SaveSiteLocalesCommandHandler implements CommandHandlerInterface
{
    /** Positions are moved out of the way first, so that the unique (site, position) holds after every row update. */
    private const int PARKED = 10000;

    public function __construct(private ConnectionInterface $db) {}

    /** @throws InvalidSiteLocales */
    public function handle(CommandInterface $command): null
    {
        if ( ! $command instanceof SaveSiteLocalesCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        $this->db->transaction(function () use ($command): void {
            $site = Site::query()->lockForUpdate()->findOrFail($command->siteId);
            $wanted = $this->check($site, $command->locales);
            // Removed languages go; the kept ones move out of the way of the new positions.
            foreach ($site->locales()->get() as $siteLocale) {
                if (array_key_exists($siteLocale->locale, $wanted)) {
                    $siteLocale->update(['position' => $siteLocale->position + self::PARKED]);
                } else {
                    $siteLocale->delete();
                }
            }

            $position = 0;

            foreach ($wanted as $code => $homePageId) {
                $site->locales()->updateOrCreate(['locale' => $code], ['position' => $position++, 'home_page_id' => $homePageId]);
                $site->settingsFor($code);
            }
        });

        return null;
    }

    /**
     * @param  list<array{locale: string, home_page_id?: int|null}>  $locales
     * @return array<string, int|null> code => home page id, in order
     *
     * @throws InvalidSiteLocales
     */
    private function check(Site $site, array $locales): array
    {
        $problems = [];
        $wanted = [];

        foreach ($locales as $item) {
            $code = ContentLocale::normalise($item['locale']);

            if ( ! ContentLocale::isValid($code)) {
                $problems[] = "\"{$item['locale']}\" is not a language code (cs, en, de-at).";

                continue;
            }

            if (array_key_exists($code, $wanted)) {
                $problems[] = "The language {$code} is listed twice.";

                continue;
            }

            $homePageId = $item['home_page_id'] ?? null;

            if ($homePageId !== null && ! $site->pages()->whereKey($homePageId)->where('locale', $code)->exists()) {
                $problems[] = "The home page of {$code} must be a page in {$code} on this site.";
            }

            $wanted[$code] = $homePageId;
        }

        if ($wanted === [] && $problems === []) {
            $problems[] = 'A site has at least one language.';
        }

        foreach (SiteLocale::query()->where('site_id', $site->id)->whereNotIn('locale', array_keys($wanted))->get() as $removed) {
            if (Page::query()->onSite($site->id)->published()->where('locale', $removed->locale)->exists()) {
                $problems[] = "The language {$removed->locale} still has published pages on this site: unpublish them first.";
            }
        }

        if ($problems !== []) {
            throw new InvalidSiteLocales($problems);
        }

        return $wanted;
    }
}
