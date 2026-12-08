@props(['kind', 'mode' => null])
{{-- components/KindIcon.tsx: one glyph per kind, the mode first for a
     challenge. A kind with no glyph draws nothing. --}}
@php
    $glyph = match (true) {
        $mode === 'warpath' => '<path d="M4 17l5-5 5 3 4.5-6"></path><circle cx="20" cy="7" r="2.5"></circle>',
        $mode === 'conquest' => '<circle cx="6" cy="7" r="2.5"></circle><circle cx="18" cy="8" r="2.5"></circle><circle cx="12" cy="18" r="2.5"></circle><path d="M8.5 7.2l7 0.6"></path><path d="M7.2 9.2l3.6 6.6"></path><path d="M16.7 10.1l-3.4 5.8"></path>',
        $kind === 'preset' => '<rect x="3" y="5" width="7" height="14" rx="2"></rect><rect x="14" y="5" width="7" height="14" rx="2"></rect><path d="M12 3v18"></path>',
        $kind === 'setup-pack' => '<path d="M12 3l9 4.5-9 4.5-9-4.5L12 3z"></path><path d="M3 12.5l9 4.5 9-4.5"></path><path d="M3 17l9 4.5 9-4.5"></path>',
        $kind === 'scenario' => '<path d="M6 21V3"></path><path d="M6 3h12l-3 3.5L18 10H6"></path>',
        $kind === 'blueprint' => '<rect x="3" y="3" width="9" height="9" rx="1.5"></rect><rect x="15" y="3" width="6" height="6" rx="1.5"></rect><rect x="3" y="15" width="18" height="6" rx="1.5"></rect>',
        $kind === 'mod-project' => '<path d="M4 6h9"></path><path d="M17 6h3"></path><circle cx="15" cy="6" r="2"></circle><path d="M4 12h3"></path><path d="M11 12h9"></path><circle cx="9" cy="12" r="2"></circle><path d="M4 18h11"></path><path d="M19 18h1"></path><circle cx="17" cy="18" r="2"></circle>',
        $kind === 'module' => '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"></path><path d="M4 7.5l8 4.5 8-4.5"></path><path d="M12 12v9"></path>',
        $kind === 'widget' => '<rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M3 9h18"></path><path d="M9 9v11"></path>',
        $kind === 'skin' => '<path d="M12 3a9 9 0 0 0 0 18c1.4 0 2-1 2-2 0-.6-.3-1-.6-1.4-.800-1-.100-2.6 1.4-2.6H17a4 4 0 0 0 4-4c0-4.4-4-8-9-8z"></path><path d="M7.5 11.5h.01"></path><path d="M10.5 7.5h.01"></path><path d="M15.5 8h.01"></path>',
        default => null,
    };
@endphp
@if ($glyph !== null)
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" {{ $attributes }}>{!! $glyph !!}</svg>
@endif
