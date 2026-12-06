@extends('layouts.app')
@use('App\Support\Ui')

@php
    $success = 'rounded-md border border-green-900 bg-green-950/40 px-3 py-2 text-sm text-green-300';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="games" :strength="0.09" />
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        @if ($login)
            <x-ui.page-header :title="'Add runner '.$login->runner.' to your account?'">
                Approve only a runner you started yourself. It will take replays from the hub and send results as your account.
            </x-ui.page-header>
            <dl class="{{ Ui::CARD }} grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
                <dt class="text-neutral-400">Name</dt>
                <dd class="break-all">{{ $login->runner }}</dd>
                <dt class="text-neutral-400">Platform</dt>
                <dd>{{ $login->platform }}</dd>
                <dt class="text-neutral-400">Versions</dt>
                <dd>Logger version {{ $login->logger_version }}, recorder version {{ $login->recorder_version }}</dd>
            </dl>
            <form action="/add-runner/answer" method="post" class="flex flex-wrap gap-3">
                @csrf
                <button type="submit" name="answer" value="approve" class="{{ Ui::button('primary') }}">Approve</button>
                <button type="submit" name="answer" value="refuse" class="{{ Ui::button('destructive') }}">Refuse</button>
            </form>
        @else
            <x-ui.page-header title="Add a replay runner">
                Run <code class="font-mono">coilbox-runner login</code> on the computer that will run it. Enter the code your runner shows to add it to your account.
            </x-ui.page-header>
            @if ($added)
                <p role="status" class="{{ $success }}">Runner {{ $added }} is added to your account. Go back to its terminal. It will carry on by itself.</p>
            @endif
            @if ($refused)
                <p role="status" class="{{ $success }}">You refused runner {{ $refused }}. It has no key and cannot take work.</p>
            @endif
            <form action="/add-runner" method="post" class="flex flex-col gap-3">
                @csrf
                <label class="flex flex-col gap-2">
                    <span class="text-sm text-neutral-400">Code, such as WDJB-MJHT</span>
                    <input name="code" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" @if (! $added && ! $refused) autofocus @endif @if ($error) aria-invalid="true" aria-describedby="runner-code-error" @endif class="{{ Ui::FIELD }} font-mono uppercase tracking-widest aria-invalid:border-red-500">
                </label>
                @if ($error)<p id="runner-code-error" role="alert" class="text-sm text-red-400">{{ $error }}</p>@endif
                <button type="submit" class="{{ Ui::button('primary', 'base', 'self-start') }}">Continue</button>
            </form>
            <p class="text-sm text-neutral-400">Your runners' keys are listed on <a href="/account#runner-keys" class="{{ Ui::LINK }}">your account page</a>, where you can revoke them.</p>
        @endif
    </div>
</main>
@endsection
