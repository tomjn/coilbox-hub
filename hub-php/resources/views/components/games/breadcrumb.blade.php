{{-- Kept so the game pages need no change. New pages use x-ui.breadcrumb. --}}
@props(['crumbs'])
<x-ui.breadcrumb :crumbs="$crumbs" {{ $attributes }} />
