@extends('layouts.app')

@php
    use App\Support\Ui;
    $state = session('edit', []);
    $problems = $state['problems'] ?? [];
    // What was typed comes back after a refused save, so nothing is lost.
    $values = $state['values'] ?? ['title' => $item['title'], 'description' => $item['description'], 'tags' => implode(', ', $item['tags'] ?? [])];
    $id = $item['id'];
    $itemHref = $withdrawn ? '/item/'.$id.'/withdrawn' : '/item/'.$id;
    $field = fn (string $name) => Ui::FIELD.(isset($problems[$name]) ? ' border-red-500 hover:border-red-400' : '');
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="{{ Ui::PAGE_FORM }} flex flex-1 flex-col gap-8 py-12">
    <x-ui.page-header title="Edit {{ $item['title'] }}" :crumbs="[['label' => 'Gallery', 'href' => '/gallery'], ['label' => $item['title'], 'href' => $itemHref], ['label' => 'Edit']]">
        You can change the title, description and tags. To change the thing itself, publish it again, so the link people already have still gives them what it did.
    </x-ui.page-header>

    @include('publish.error-summary', ['problems' => $problems])

    <form action="/item/{{ $id }}/edit" method="post" class="group flex flex-col gap-6" novalidate>
        @csrf
        <input type="hidden" name="id" value="{{ $id }}">

        <div class="flex flex-col gap-2">
            <label for="title" class="font-medium">Title</label>
            @isset($problems['title'])
                <p id="title-error" class="text-sm font-medium text-red-400"><span class="sr-only">Error:</span> {{ $problems['title'] }}</p>
            @endisset
            <input id="title" name="title" required maxlength="120" value="{{ $values['title'] }}" @isset($problems['title']) aria-describedby="title-error" aria-invalid="true" @endisset class="{{ $field('title') }}">
        </div>

        <div class="flex flex-col gap-2">
            <label for="description" class="font-medium">Description (optional)</label>
            <p id="description-hint" class="text-sm text-neutral-400">What it is for, and why somebody would want it.</p>
            <textarea id="description" name="description" rows="5" maxlength="2000" aria-describedby="description-hint" class="{{ Ui::FIELD }}">{{ $values['description'] }}</textarea>
        </div>

        <div class="flex flex-col gap-2">
            <label for="tags" class="font-medium">Tags (optional)</label>
            <p id="tags-hint" class="text-sm text-neutral-400">Up to eight, separated by commas, such as eco, 8v8, beginner.</p>
            <input id="tags" name="tags" value="{{ $values['tags'] }}" autocapitalize="off" aria-describedby="tags-hint" class="{{ Ui::FIELD }}">
        </div>

        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
            <button type="submit" class="{{ Ui::button('primary', 'lg') }}" data-busy-label="Saving…">Save changes</button>
            <a href="{{ $itemHref }}" class="{{ Ui::LINK }} self-start text-sm sm:self-auto">Cancel</a>
        </div>
    </form>

    <section aria-labelledby="withdraw-heading" class="{{ Ui::CARD }} flex flex-col items-start gap-3">
        <h2 id="withdraw-heading" class="text-lg font-semibold">{{ $withdrawn ? 'This is withdrawn' : 'Withdraw it' }}</h2>
        <p class="text-sm text-neutral-400">{{ $withdrawn ? 'Nobody else can see it, and its import link gives nothing. You can put it back.' : 'It leaves the gallery and its import link stops working. Nothing is deleted, and you can put it back later.' }}</p>
        <form action="/item/{{ $id }}/withdraw" method="post" class="group">
            @csrf
            <input type="hidden" name="id" value="{{ $id }}">
            <input type="hidden" name="withdrawn" value="{{ $withdrawn ? 'false' : 'true' }}">
            <button type="submit" class="{{ Ui::button($withdrawn ? 'ghost' : 'destructive') }}" data-busy-label="{{ $withdrawn ? 'Putting it back…' : 'Withdrawing…' }}">{{ $withdrawn ? 'Put it back' : 'Withdraw it' }}</button>
        </form>
    </section>
</main>
@endsection

@push('scripts')
    <script>
        document.querySelector('[data-error-summary]')?.focus();
    </script>
    @include('publish.busy-script')
@endpush
