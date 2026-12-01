{{--
    The report control for a replay page (#671). A disclosure, so it opens
    without a script. After a post, `state` is the answer and the form stays
    open with it when it was refused.
--}}
@props(['gameId', 'signedIn', 'state' => null])
@php $refused = $state !== null && ! $state['ok']; @endphp
<div id="replay-report" class="flex flex-col">
    @if ($state['ok'] ?? false)
        <p role="status" class="text-sm text-neutral-400">{{ $state['message'] }}</p>
    @elseif (! $signedIn)
        <p class="text-sm text-neutral-400"><a href="/sign-in?next={{ rawurlencode('/replays/'.$gameId) }}" class="underline underline-offset-4 hover:text-neutral-200 active:text-neutral-200">Sign in</a> to report this replay.</p>
    @else
        <details class="group flex flex-col" @if ($refused) open @endif>
            <summary class="w-fit cursor-pointer text-sm text-neutral-400 transition-colors hover:text-neutral-200 active:text-neutral-200">Report this replay</summary>
            <form action="/replays/{{ rawurlencode($gameId) }}/report" method="post" class="mt-3 flex max-w-xl flex-col gap-3 rounded-md border border-neutral-800 bg-card p-4">
                @csrf
                <div class="flex flex-col gap-1.5">
                    <label class="text-sm font-medium text-neutral-200" for="replay-report-reason">What is wrong with this replay?</label>
                    <p id="replay-report-hint" class="text-sm text-neutral-400">If you played in this match and want it taken down, say so. Moderators read every report.</p>
                    <textarea id="replay-report-reason" name="reason" rows="3" required maxlength="1000" aria-describedby="replay-report-hint" class="{{ App\Support\Ui::FIELD }}">{{ old('reason') }}</textarea>
                </div>
                @if ($refused)
                    <p role="alert" class="text-sm text-red-400">{{ $state['message'] }}</p>
                @endif
                <button type="submit" class="{{ App\Support\Ui::button('ghost', 'md', 'self-start') }}">Send report</button>
            </form>
        </details>
    @endif
</div>
