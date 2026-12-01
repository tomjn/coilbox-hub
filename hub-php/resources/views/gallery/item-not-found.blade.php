@extends('errors.404')

{{-- The hub's 404, for a signed in visitor, who may be the item's author or a moderator. A banner above it, because @parent draws the 404 itself. --}}
@section('content')
<div class="border-b border-neutral-800 bg-card">
    <p class="{{ App\Support\Ui::PAGE_READING }} py-3 text-sm text-neutral-300">If you withdrew this item, or you moderate the hub, you can still <a href="/item/{{ $id }}/withdrawn" class="{{ App\Support\Ui::LINK }}">see it on its withdrawn page</a>.</p>
</div>
@parent
@endsection
