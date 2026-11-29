{{--
    The changes a pending revision would make to its page: for each changed field the lines of the live value and of the
    proposed one. Plain markup with inline colours so that it needs no compiled theme and reads in both colour modes.
--}}
<div>
    @forelse ($changes as $change)
        <div style="margin-bottom: 1rem;">
            <div style="font-weight: 600; margin-bottom: 0.25rem;">{{ $change->label }}</div>
            <div style="font-family: ui-monospace, monospace; font-size: 0.85rem; border: 1px solid rgba(128, 128, 128, 0.3); border-radius: 0.375rem; overflow: hidden;">
                @foreach ($change->lines as $line)
                    <div style="white-space: pre-wrap; padding: 0 0.5rem; @if ($line->op === \App\Domain\Cms\Diff\DiffOp::Removed) background: rgba(239, 68, 68, 0.18); @elseif ($line->op === \App\Domain\Cms\Diff\DiffOp::Added) background: rgba(34, 197, 94, 0.18); @endif">{{ match ($line->op) {
                        \App\Domain\Cms\Diff\DiffOp::Removed => '- ',
                        \App\Domain\Cms\Diff\DiffOp::Added => '+ ',
                        \App\Domain\Cms\Diff\DiffOp::Same => '  ',
                    } }}{{ $line->text }}</div>
                @endforeach
            </div>
        </div>
    @empty
        <p>This proposal does not differ from the live page.</p>
    @endforelse
</div>
