@extends('layouts.app')
@use('App\Domain\Skins\Skins')
@use('App\Support\Ui')
@php
    $path = Skins::pagePath($skin['id']);
    $crumbs = [
        ['label' => 'Gallery', 'href' => '/gallery'],
        ['label' => 'Skins', 'href' => '/gallery?kind='.Skins::KIND],
        ['label' => $skin['title'], 'href' => $path],
        ['label' => 'Edit'],
    ];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Edit listing" :crumbs="$crumbs">
            You can change the picture here. The title, description, author credit and licence come from <code class="font-mono text-neutral-200">skin.json</code>, so change them in the repo.
        </x-ui.page-header>

        <x-ui.picture-form id="skin-image" name="Picture" :path="$path" :url="$skin['image_url']" :max-image-kb="$maxImageKb" :answer="session('skinImage')" variant="primary" shape="aspect-[3/2] w-full max-w-sm object-cover">Shown on the listing and its gallery card, cropped to 3 by 2.</x-ui.picture-form>
    </div>
</main>
@vite('resources/js/games/edit.ts')
<x-ui.busy-submit />
@endsection
