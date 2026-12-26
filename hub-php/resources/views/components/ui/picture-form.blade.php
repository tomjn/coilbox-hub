{{--
    The section for a listing's or a lobby server's picture, with its upload and
    remove forms. `name` is what the picture is called, `path` takes `/image`
    and `/image/remove` posts, and the slot says where the picture is shown.
    `answer` is the last post's ok and message, where the page shows it here.
--}}
@use('App\Support\Ui')
@props(['id', 'name', 'path', 'url', 'maxImageKb', 'shape', 'kind' => 'card', 'answer' => null, 'variant' => 'ghost'])
@php
    $noun = strtolower($name);
    $action = ($url === null ? 'Upload ' : 'Replace ').$noun;
@endphp
<section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="{{ $id }}">
    <h2 id="{{ $id }}" class="{{ Ui::SECTION_LABEL }}">{{ $name }}</h2>
    <p class="text-sm text-neutral-400">{{ $slot }} PNG or WebP, up to {{ $maxImageKb }} KB. A larger picture or a JPEG is shrunk or converted before it is sent.</p>
    @if ($url !== null)
        <img src="{{ $url }}" alt="The current {{ $noun }}" class="rounded-md border border-neutral-800 bg-black {{ $shape }}">
    @endif
    @if (is_array($answer))
        <p role="{{ $answer['ok'] ? 'status' : 'alert' }}" class="text-sm {{ $answer['ok'] ? 'text-neutral-300' : 'text-red-400' }}">{{ $answer['message'] }}</p>
    @endif
    {{-- The game picture script shrinks or converts the file and writes what it did into `note`. --}}
    <form method="post" action="{{ $path }}/image" enctype="multipart/form-data" class="flex flex-col gap-3" data-game-image>
        @csrf
        <input type="hidden" name="kind" value="{{ $kind }}">
        <input type="hidden" name="note" value="">
        <label for="{{ $id }}-file" class="text-sm text-neutral-400">{{ $name }} file</label>
        <input id="{{ $id }}-file" type="file" name="image" accept="image/png,image/webp,image/jpeg" required class="{{ Ui::FILE }}">
        <p role="alert" class="hidden text-sm text-red-400" data-refusal></p>
        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" class="{{ Ui::button($variant) }}" data-label="{{ $action }}">{{ $action }}</button>
        </div>
    </form>
    @if ($url !== null)
        <form method="post" action="{{ $path }}/image/remove">
            @csrf
            <input type="hidden" name="kind" value="{{ $kind }}">
            <button type="submit" class="{{ Ui::button('quiet') }}">Remove {{ $noun }}</button>
        </form>
    @endif
</section>
