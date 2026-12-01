{{-- The authenticator code field, with its error under it. Pass `error` and,
     on a page that is only for the code, `autofocus`. --}}
@php
    $error ??= null;
    $autofocus ??= false;
@endphp
<div class="flex flex-col gap-2">
    <label for="code" class="text-sm text-neutral-400">Code from your authenticator app</label>
    <input id="code" name="code" required inputmode="numeric" autocomplete="one-time-code" spellcheck="false" @if ($autofocus) autofocus @endif
        @if ($error) aria-invalid="true" aria-describedby="code-error" @endif
        class="{{ \App\Support\Ui::FIELD }} max-w-48 font-mono text-lg tracking-[0.3em] aria-invalid:border-red-500">
    @if ($error)<p id="code-error" role="alert" class="text-sm text-red-400">{{ $error }}</p>@endif
</div>
