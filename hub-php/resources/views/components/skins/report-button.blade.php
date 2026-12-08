{{--
    The report control for a skin page (#978), as a replay's. A disclosure, so
    it opens without a script. After a post, `state` is the answer and the form
    stays open with it when it was refused.
--}}
@props(['path', 'signedIn', 'state' => null])
@php $refused = $state !== null && ! $state['ok']; @endphp
<div id="skin-report" class="flex flex-col">
    @if ($state['ok'] ?? false)
        <p role="status" class="text-sm text-neutral-400">{{ $state['message'] }}</p>
    @elseif (! $signedIn)
        <p class="text-sm text-neutral-400"><a href="/sign-in?next={{ rawurlencode($path) }}" class="underline underline-offset-4 hover:text-neutral-200 active:text-neutral-200">Sign in</a> to report this skin.</p>
    @else
        <details class="group flex flex-col" @if ($refused) open @endif>
            <summary class="w-fit cursor-pointer py-1 text-sm text-neutral-400 transition-colors hover:text-neutral-200 active:text-neutral-200">Report this skin</summary>
            <form action="{{ $path }}/report" method="post" class="mt-3 flex max-w-xl flex-col gap-3 rounded-md border border-neutral-800 bg-card p-4">
                @csrf
                <div class="flex flex-col gap-1.5">
                    <label class="text-sm font-medium text-neutral-200" for="skin-report-reason">What is wrong with this skin?</label>
                    <p id="skin-report-hint" class="text-sm text-neutral-400">Say if it misleads or abuses players. Moderators read every report.</p>
                    <textarea id="skin-report-reason" name="reason" rows="3" required maxlength="{{ App\Domain\Skins\SkinModeration::MAX_REASON }}" aria-describedby="skin-report-hint" class="{{ App\Support\Ui::FIELD }}">{{ old('reason') }}</textarea>
                </div>
                @if ($refused)
                    <p role="alert" class="text-sm text-red-400">{{ $state['message'] }}</p>
                @endif
                <button type="submit" class="{{ App\Support\Ui::button('ghost', 'md', 'self-start') }}">Send report</button>
            </form>
        </details>
    @endif
</div>
