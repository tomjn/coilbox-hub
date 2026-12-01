{{--
    The report control for a map page. components/MapReportButton.tsx.

    A button that opens the form. The form is in the page from the start and
    hidden, and resources/js/maps/page.js swaps it in and posts it. After a post
    without a script, `state` is the answer and the form is shown with it.
--}}
@props(['mapId', 'slug', 'state' => null])
@use('App\Domain\Maps\Report')
@use('App\Support\Ui')
@php $open = $state !== null; @endphp
<div id="map-report" class="flex flex-col" data-map-report>
    @if ($state['ok'] ?? false)
        <p role="status" class="text-sm text-neutral-400">{{ $state['message'] }}</p>
    @else
        <button type="button" class="self-start text-sm {{ Ui::LINK }}" data-map-report-open @if ($open) hidden @endif>Report a problem with this map</button>
        <form action="/map/{{ rawurlencode($slug) }}/report" method="post" class="{{ Ui::CARD }} flex flex-col gap-4" data-map-report-form @unless ($open) hidden @endunless>
            @csrf
            <input type="hidden" name="map_id" value="{{ $mapId }}">
            <fieldset class="flex flex-col gap-1.5">
                <legend class="mb-1 text-sm font-medium text-neutral-200">What is wrong with this map? <span class="font-normal text-neutral-400">No account needed.</span></legend>
                @foreach (Report::KINDS as $value => $label)
                    <label class="flex items-center gap-2 py-0.5 text-sm text-neutral-200"><input type="radio" name="kind" value="{{ $value }}" required>{{ $label }}</label>
                @endforeach
            </fieldset>
            <div class="flex flex-col gap-1.5">
                <label class="text-sm font-medium text-neutral-200" for="map-report-reason">Tell us more</label>
                <textarea id="map-report-reason" name="reason" rows="3" required maxlength="1000" class="{{ Ui::FIELD }} resize-y"></textarea>
            </div>
            <p role="alert" class="text-sm text-red-400" data-map-report-error @unless ($open) hidden @endunless>{{ $state['message'] ?? '' }}</p>
            <div class="flex gap-3">
                <button type="submit" class="{{ Ui::button('ghost') }}">Send</button>
                <button type="button" class="{{ Ui::button('quiet') }}" data-map-report-cancel>Cancel</button>
            </div>
        </form>
    @endif
</div>
