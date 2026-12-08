<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Domain\Providers\Filament\AdminPanelProvider;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property bool $is_admin
 * @property ?string $locale the language of the admin panel the user chose (App\Infrastructure\Filament\PanelLanguage)
 * @property-read Collection<int, Site> $sites
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
#[UseFactory(UserFactory::class)]
class User extends Authenticatable implements
    // @esoul-slot user-interfaces
    HasTenants, FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    // @esoul-slot user-traits

    /**
     * Administrators and the members of a site (`site_user`) may open the admin panel. `is_admin` is deliberately not
     * mass assignable; `php artisan admin:promote <email>` sets it. Administrators manage the sites; in the `scoped` site
     * mode a member edits only the sites they belong to.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === AdminPanelProvider::PANEL_ID && ($this->is_admin || $this->sites()->exists());
    }

    /**
     * The sites this user edits: every site for an administrator, the memberships for anybody else.
     *
     * @return BelongsToMany<Site, $this>
     */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class);
    }

    /** @return Collection<int, Site> */
    public function getTenants(Panel $panel): Collection
    {
        return $this->is_admin ? Site::query()->orderBy('name')->get() : $this->sites()->orderBy('name')->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Site && ($this->is_admin || $this->sites()->whereKey($tenant->getKey())->exists());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
        ];
    }
}
