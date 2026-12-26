{{--
    The report control for a replay page (#671) or a skin page (#978). A
    disclosure, so it opens without a script. After a post, `state` is the
    answer and the form stays open with it when it was refused. `noun` names
    the thing and starts the ids, which the controllers send people back to.
    The slot says what is worth reporting.
--}}
@props(['noun', 'path', 'signedIn', 'state' => null])
@php $refused = $state !== null && ! $state['ok']; @endphp
<div id="{{ $noun }}-report" class="flex flex-col">
    @if ($state['ok'] ?? false)
        <p role="status" class="text-sm text-neutral-400">{{ $state['message'] }}</p>
    @elseif (! $signedIn)
        <p class="text-sm text-neutral-400"><a href="/sign-in?next={{ rawurlencode($path) }}" class="underline underline-offset-4 hover:text-neutral-200 active:text-neutral-200">Sign in</a> to report this {{ $noun }}.</p>
    @else
        <details class="group flex flex-col" @if ($refused) open @endif>
            <summary class="w-fit cursor-pointer py-1 text-sm text-neutral-400 transition-colors hover:text-neutral-200 active:text-neutral-200">Report this {{ $noun }}</summary>
            <form action="{{ $path }}/report" method="post" class="mt-3 flex max-w-xl flex-col gap-3 rounded-md border border-neutral-800 bg-card p-4">
                @csrf
                <div class="flex flex-col gap-1.5">
                    <label class="text-sm font-medium text-neutral-200" for="{{ $noun }}-report-reason">What is wrong with this {{ $noun }}?</label>
                    <p id="{{ $noun }}-report-hint" class="text-sm text-neutral-400">{{ $slot }} Moderators read every report.</p>
                    <textarea id="{{ $noun }}-report-reason" name="reason" rows="3" required maxlength="{{ App\Domain\Moderation\Reports::MAX_REASON }}" aria-describedby="{{ $noun }}-report-hint" class="{{ App\Support\Ui::FIELD }}">{{ old('reason') }}</textarea>
                </div>
                @if ($refused)
                    <p role="alert" class="text-sm text-red-400">{{ $state['message'] }}</p>
                @endif
                <button type="submit" class="{{ App\Support\Ui::button('ghost', 'md', 'self-start') }}">Send report</button>
            </form>
        </details>
    @endif
</div>
