<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\FormSubmissions;

use App\Domain\Cms\FormMailStatus;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\FormSubmissions\Pages\ListFormSubmissions;
use App\Infrastructure\Filament\Resources\FormSubmissions\Pages\ViewFormSubmission;
use App\Infrastructure\Models\FormSubmission;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Messages from the forms of the website (POST /forms/contact). Read-only: a submission is created by a visitor,
 * never edited; deleting is allowed so the retention period of the project can be kept (docs/forms.md).
 */
final class FormSubmissionResource extends Resource
{
    protected static ?string $model = FormSubmission::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInbox;

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return langText('admin.formSubmissions.modelLabel');
    }

    public static function getPluralModelLabel(): string
    {
        return langText('admin.formSubmissions.pluralModelLabel');
    }

    /** The label in Filament's own phrases ("Create :label", the record title): the form a sentence takes after a verb. */
    public static function getTitleCaseModelLabel(): string
    {
        return langText('admin.formSubmissions.labelInAction');
    }

    /** The heading of the list and the breadcrumb. */
    public static function getTitleCasePluralModelLabel(): string
    {
        return langText('admin.formSubmissions.heading');
    }

    public static function getNavigationLabel(): string
    {
        return langText('admin.formSubmissions.navigationLabel');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(langText('admin.formSubmissions.section.submission'))->columns(2)->schema([
                TextEntry::make('name')->label(langText('admin.formSubmissions.field.name')),
                TextEntry::make('email')->label(langText('admin.formSubmissions.field.email'))->copyable(),
                TextEntry::make('form')->label(langText('admin.formSubmissions.field.form')),
                TextEntry::make('created_at')->label(langText('admin.formSubmissions.field.createdAt'))->dateTime(),
                TextEntry::make('locale')->label(langText('admin.formSubmissions.field.locale'))->visible(static fn (FormSubmission $record): bool => $record->locale !== null),
                TextEntry::make('mail_status')
                    ->label(langText('admin.formSubmissions.field.mailStatus'))
                    ->badge()
                    ->formatStateUsing(static fn (FormMailStatus $state): string => langText($state->textKey()))
                    ->color(static fn (FormMailStatus $state): string => $state->color()),
                TextEntry::make('recaptcha_score')->label(langText('admin.formSubmissions.field.recaptchaScore'))->placeholder(langText('admin.formSubmissions.field.recaptchaNotVerified')),
                TextEntry::make('message')->label(langText('admin.formSubmissions.field.message'))->columnSpanFull()->extraAttributes(['class' => 'whitespace-pre-line']),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('site.name')->label(langText('admin.formSubmissions.field.site'))->placeholder('—')->visible(static fn (): bool => CmsAdmin::sites()->count() > 1),
                TextColumn::make('name')->label(langText('admin.formSubmissions.field.name'))->searchable(),
                TextColumn::make('email')->label(langText('admin.formSubmissions.field.email'))->searchable(),
                TextColumn::make('mail_status')
                    ->label(langText('admin.formSubmissions.field.mailStatus'))
                    ->badge()
                    ->formatStateUsing(static fn (FormMailStatus $state): string => langText($state->textKey()))
                    ->color(static fn (FormMailStatus $state): string => $state->color()),
                TextColumn::make('created_at')->label(langText('admin.formSubmissions.field.createdAt'))->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([ViewAction::make(), DeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    /** @return Builder<FormSubmission> */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<FormSubmission> $query */
        $query = parent::getEloquentQuery();

        // Personal data: a member reads the submissions of their sites only, in the `shared` mode too.
        return CmsAdmin::scopeByMemberSites(CmsAdmin::scopeBySiteId($query))->with('site');
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListFormSubmissions::route('/'),
            'view' => ViewFormSubmission::route('/{record}'),
        ];
    }
}
