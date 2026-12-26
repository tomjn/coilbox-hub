@extends('layouts.app')
@use('App\Domain\Widgets\Widgets')
@use('App\Support\Ui')
@php
    $path = Widgets::pagePath($widget['id']);
    $edit = session('widgetEdit');
    $section = 'flex flex-col gap-4 border-t border-neutral-900 pt-6';
    $crumbs = [
        ['label' => 'Gallery', 'href' => '/gallery'],
        ['label' => 'Widgets', 'href' => '/gallery?kind='.Widgets::KIND],
        ['label' => $widget['title'], 'href' => $path],
        ['label' => 'Edit'],
    ];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Edit listing" :crumbs="$crumbs">
            The address and licence come from the widget file. To move the widget, change the <code class="font-mono text-neutral-200">@updateURL</code> line in the file itself.
        </x-ui.page-header>

        <dl class="flex flex-col gap-1 text-sm">
            <dt class="text-neutral-400">File address</dt>
            <dd class="break-all font-mono text-neutral-200">{{ $widget['source_url'] }}</dd>
            <dt class="mt-3 text-neutral-400">Licence</dt>
            <dd class="text-neutral-200">{{ $widget['licence'] ?? 'Not given' }}</dd>
        </dl>

        <section class="{{ $section }}" aria-labelledby="widget-details">
            <h2 id="widget-details" class="{{ Ui::SECTION_LABEL }}">Details</h2>
            @if (is_array($edit))
                <p role="{{ $edit['ok'] ? 'status' : 'alert' }}" class="text-sm {{ $edit['ok'] ? 'text-neutral-300' : 'text-red-400' }}">{{ $edit['message'] }}</p>
            @endif
            <form method="post" action="{{ $path }}/edit" class="flex flex-col gap-4">
                @csrf
                <label class="flex flex-col gap-1.5 text-sm">
                    <span class="text-neutral-400">Title</span>
                    <input name="title" required maxlength="{{ $max['title'] }}" value="{{ $values['title'] }}" autocomplete="off" class="{{ Ui::FIELD }}">
                </label>
                <label class="flex flex-col gap-1.5 text-sm">
                    <span class="text-neutral-400">Description, optional</span>
                    <textarea name="description" rows="4" maxlength="{{ $max['description'] }}" class="{{ Ui::FIELD }}">{{ $values['description'] }}</textarea>
                </label>
                <label class="flex flex-col gap-1.5 text-sm">
                    <span class="text-neutral-400">Author</span>
                    <input name="author" required maxlength="{{ $max['author'] }}" value="{{ $values['author'] }}" autocomplete="off" class="{{ Ui::FIELD }}">
                </label>
                <x-widgets.game-picker :games="$games" :picked="$picked" later="You can add it here once the game is on the hub." />
                <div>
                    <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Saving…">Save the listing</button>
                </div>
            </form>
        </section>

        <x-ui.picture-form id="widget-image" name="Image" :path="$path" :url="$widget['image_url']" :max-image-kb="$maxImageKb" :answer="session('widgetImage')" shape="aspect-[3/2] w-full max-w-sm object-cover">Shown on the listing and its gallery card, cropped to 3 by 2.</x-ui.picture-form>
    </div>
</main>
@vite('resources/js/games/edit.ts')
<x-ui.busy-submit />
@endsection
