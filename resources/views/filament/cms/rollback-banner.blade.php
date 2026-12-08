{{-- Sites in view that serve a rolled back release (App\Infrastructure\Filament\RollbackNotice). --}}
<div style="display: grid; gap: 0.75rem; margin-top: 2rem;">
    @foreach ($notices as $notice)
        <x-filament::callout color="danger" icon="heroicon-o-arrow-uturn-left" :heading="$notice['heading']" :description="$notice['description']">
            <x-slot name="footer">
                <x-filament::link :href="$publishUrl">@langText('admin.publish.rollbackNotice.openPublish')</x-filament::link>
            </x-slot>
        </x-filament::callout>
    @endforeach
</div>
