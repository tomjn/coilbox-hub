@extends('layouts.app', ['title' => 'Your account', 'robots' => 'noindex'])

@php
    use App\Domain\Account\AccountRules;
    use App\Http\Controllers\Auth\AccountController;
    use App\Support\Ui;
    $rename = session('rename', []);
    $delete = session('delete', []);
    $unlink = session('unlink', []);
    $enrol = session('enrol', []);
    $confirm = session('confirm', []);
    $remove = session('remove', []);
    $runnerKeyError = session('runner_key_error');
    $mayChange = $authenticators === [] || $verified;
    $last = count($methods) <= 1;
    $card = Ui::CARD.' flex flex-col gap-4';
    $heading = 'text-base font-semibold';
    $notice = 'rounded-md border border-amber-900 bg-amber-950/40 px-3 py-2 text-sm text-amber-200';
    $success = 'rounded-md border border-green-900 bg-green-950/40 px-3 py-2 text-sm text-green-300';
    // A "Remove" that opens a confirmation instead of acting at once.
    $summary = Ui::button('quiet', 'sm', 'ml-auto block w-fit cursor-pointer list-none [&::-webkit-details-marker]:hidden');
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="games" :strength="0.09" />
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        <x-ui.page-header title="Your account">
            Signed in as {{ $name }}, with {{ $published }} {{ $published === 1 ? 'thing' : 'things' }} published.
        </x-ui.page-header>

        <ul class="flex flex-col gap-2 text-sm">
            <li><a href="/profile/{{ $userId }}" class="{{ Ui::LINK }}">Your public profile</a></li>
            <li><a href="/gallery?account={{ $userId }}" class="{{ Ui::LINK }}">Everything you have published</a></li>
            <li><a href="/account/uploads" class="{{ Ui::LINK }}">Maps and games you uploaded from Coilbox</a></li>
            <li><a href="/account/mirror-requests" class="{{ Ui::LINK }}">Your requests to add a mirror</a></li>
        </ul>

        <section aria-labelledby="name-heading" class="{{ $card }}">
            <h2 id="name-heading" class="{{ $heading }}">Display name</h2>
            <form action="/account/rename" method="post" class="flex flex-col gap-3">
                @csrf
                <label class="flex flex-col gap-2">
                    <span class="text-sm text-neutral-400">The name other people see on what you publish</span>
                    <input name="displayName" required value="{{ $rename['typed'] ?? $name }}" autocomplete="nickname" spellcheck="false" aria-describedby="display-name-help{{ isset($rename['error']) ? ' display-name-error' : '' }}" @isset($rename['error']) aria-invalid="true" @endisset class="{{ Ui::FIELD }} aria-invalid:border-red-500">
                </label>
                <p id="display-name-help" class="text-sm text-neutral-400">{{ AccountRules::DISPLAY_NAME_MIN }} to {{ AccountRules::DISPLAY_NAME_MAX }} characters. Nobody else can hold the same name, whatever the capital letters.</p>
                @isset($rename['error'])<p id="display-name-error" role="alert" class="text-sm text-red-400">{{ $rename['error'] }}</p>@endisset
                @isset($rename['saved'])<p role="status" class="{{ $success }}">Saved. You are now {{ $rename['saved'] }}.</p>@endisset
                <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start') }}">Save name</button>
            </form>
        </section>

        <section id="sign-in-methods" aria-labelledby="methods-heading" class="{{ $card }} scroll-mt-24">
            <h2 id="methods-heading" class="{{ $heading }}">How you sign in</h2>
            <p class="text-sm text-neutral-400">Each of these signs you in to this same account. Link a second one, so that losing access to one does not lose you your account or what you published.</p>
            @if ($linkFailure)<p role="alert" class="text-sm text-red-400">{{ $linkFailure }}</p>@endif
            <ul class="flex flex-col divide-y divide-neutral-800">
                @foreach ($methods as $method)
                    @php $failed = ($unlink['identityId'] ?? null) === $method['identityId'] && isset($unlink['error']); @endphp
                    <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-3 text-sm first:pt-0 last:pb-0">
                        <span class="flex min-w-0 items-center gap-2">
                            @if (isset(\App\Auth\HubSignIn::PROVIDERS[$method['provider']]))<x-provider-logo :provider="$method['provider']" />@endif
                            <span class="min-w-0">{{ $method['label'] }}@if ($method['account'])<span class="break-all text-neutral-400"> as {{ $method['account'] }}</span>@endif</span>
                        </span>
                        @if ($mayChange && $last)
                            <button type="button" disabled aria-describedby="last-{{ $method['identityId'] }}" class="{{ Ui::button('quiet', 'sm') }}">Remove<span class="sr-only"> {{ $method['label'] }}</span></button>
                            <p id="last-{{ $method['identityId'] }}" class="basis-full text-neutral-400">{{ AccountRules::LAST_METHOD_REASON }}</p>
                        @elseif ($mayChange)
                            <details class="group ml-auto open:basis-full" @if ($failed) open @endif>
                                <summary class="{{ $summary }}"><span class="group-open:hidden">Remove<span class="sr-only"> {{ $method['label'] }}</span></span><span class="hidden group-open:inline">Cancel<span class="sr-only"> removing {{ $method['label'] }}</span></span></summary>
                                <form action="/account/unlink" method="post" class="mt-3 flex flex-col gap-3 rounded-md border border-neutral-800 p-4">
                                    @csrf
                                    <input type="hidden" name="identityId" value="{{ $method['identityId'] }}">
                                    <p class="text-neutral-300">You will not be able to sign in with {{ $method['label'] }} any more. You can link it again later.</p>
                                    @if ($failed)<p role="alert" class="text-red-400">{{ $unlink['error'] }}</p>@endif
                                    <button type="submit" class="{{ Ui::button('destructive', 'base', 'self-start') }}">Remove {{ $method['label'] }}</button>
                                </form>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if (! $mayChange)
                <p class="text-sm text-neutral-400">To add or remove a way to sign in, <a href="{{ AccountController::stepUpPath('/account#sign-in-methods') }}" class="{{ Ui::LINK }}">enter a code from your authenticator</a>.</p>
            @elseif ($linkable !== [])
                <div class="flex flex-wrap gap-3">
                    @foreach ($linkable as $id => $label)
                        <form action="/auth/link" method="post">
                            @csrf
                            <input type="hidden" name="provider" value="{{ $id }}">
                            <button type="submit" class="{{ Ui::button('ghost', 'sm', 'inline-flex items-center gap-2') }}"><x-provider-logo :provider="$id" />Link {{ $label }}</button>
                        </form>
                    @endforeach
                </div>
            @endif
        </section>

        @if ($showAuthenticators)
            <section id="second-factor" aria-labelledby="authenticator-heading" class="{{ $card }} scroll-mt-24">
                <h2 id="authenticator-heading" class="{{ $heading }}">Authenticator app</h2>
                @if ($confirm['done'] ?? false)
                    <p role="status" class="{{ $success }}">{{ ($confirm['hub'] ?? false) ? 'Done. Your authenticator is set up.' : 'Done. Your authenticator is set up, and any other place you were signed in has been signed out.' }}</p>
                @endif
                @if (in_array('verify', $access, true))
                    <p role="status" class="{{ $notice }}">What you have been trusted with here, such as moderation, needs a code from your authenticator in this session. <a href="{{ AccountController::stepUpPath('/account') }}" class="underline underline-offset-4">Enter your code</a>.</p>
                @elseif (in_array('enrol', $access, true))
                    <p role="status" class="{{ $notice }}">What you have been trusted with here, such as moderation, now needs an authenticator. Set one up below to use it again.</p>
                @elseif ($holdsCapability && $authenticators === [] && ! $enrolment)
                    <p class="{{ $notice }}">You have been trusted with things here, such as moderation. Set up an authenticator so that somebody who gets hold of your sign in cannot use them.</p>
                @endif
                @unless ($enrolment)
                    <p class="text-sm text-neutral-400">An authenticator app on your phone gives you a code to type after signing in. Moderation and anything else you have been trusted with then need that code as well as your sign in. If you lose your only authenticator, the hub&apos;s maintainer has to remove it before you can use those again, so add a spare.</p>
                @endunless
                @if ($authenticators !== [])
                    <ul class="flex flex-col divide-y divide-neutral-800">
                        @foreach ($authenticators as $factor)
                            @php $failed = ($remove['factorId'] ?? null) === $factor['id'] && isset($remove['error']); @endphp
                            <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-3 text-sm first:pt-0 last:pb-0">
                                <span>Authenticator added <x-ui.date-time :value="$factor['createdAt']" /></span>
                                @if ($verified)
                                    <details class="group ml-auto open:basis-full" @if ($failed) open @endif>
                                        <summary class="{{ $summary }}"><span class="group-open:hidden">Remove<span class="sr-only"> this authenticator</span></span><span class="hidden group-open:inline">Cancel<span class="sr-only"> removing this authenticator</span></span></summary>
                                        <form action="/account/factor/remove" method="post" class="mt-3 flex flex-col gap-3 rounded-md border border-neutral-800 p-4">
                                            @csrf
                                            <input type="hidden" name="factorId" value="{{ $factor['id'] }}">
                                            <p class="text-neutral-300">
                                                Its codes will stop working on the hub.
                                                @if (count($authenticators) === 1 && $holdsCapability) It is your only one, so moderation and anything else you have been trusted with will no longer need a code. @endif
                                            </p>
                                            @if ($failed)<p role="alert" class="text-red-400">{{ $remove['error'] }}</p>@endif
                                            <button type="submit" class="{{ Ui::button('destructive', 'base', 'self-start') }}">Remove this authenticator</button>
                                        </form>
                                    </details>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @elseif (! $enrolment)
                    <p class="text-sm text-neutral-400">You have no authenticator set up.</p>
                @endif
                @if (! $mayChange)
                    <p class="text-sm text-neutral-400">To add or remove an authenticator, <a href="{{ AccountController::stepUpPath('/account#second-factor') }}" class="{{ Ui::LINK }}">enter a code from one you already have</a>.</p>
                @endif
                @if ($enrolment)
                    @php $hasQr = $enrolment['qrCode'] !== ''; $uri = $enrolment['uri'] ?? null; @endphp
                    <ol class="flex flex-col gap-6 border-t border-neutral-800 pt-5">
                        <li class="flex flex-col gap-3">
                            <h3 class="text-sm font-medium">1. Add the hub to your authenticator app</h3>
                            @if ($uri)
                                {{-- On a phone the app is usually on the same device, so a QR code cannot be scanned. --}}
                                <a href="{{ $uri }}" class="{{ Ui::button('ghost', 'base', 'self-start'.($hasQr ? ' sm:hidden' : '')) }}">Open in your authenticator app</a>
                            @endif
                            @if ($hasQr)
                                @if ($uri)
                                    <p class="text-sm text-neutral-400 sm:hidden">Or, if the app is on another device, scan this code with it.</p>
                                @endif
                                <p class="text-sm text-neutral-400 {{ $uri ? 'hidden sm:block' : '' }}">Scan this code with the app.</p>
                                <img src="{{ $enrolment['qrCode'] }}" alt="QR code to add the hub to your authenticator app" class="w-48 self-start rounded bg-white sm:w-56">
                                @if ($uri)
                                    <p class="hidden text-sm text-neutral-400 sm:block">If you cannot scan it, <a href="{{ $uri }}" class="{{ Ui::LINK }}">open this link</a> on the device with your authenticator app.</p>
                                @endif
                            @endif
                            <p class="text-sm text-neutral-400">Or type this key into the app, and choose a time based code:</p>
                            {{-- Shown in groups of four, but copied as one key, because the groups are spans with no spaces between them. --}}
                            <code class="select-all self-start rounded bg-neutral-900 px-3 py-2 font-mono text-base text-neutral-100">@foreach (str_split($enrolment['secret'], 4) as $chunk)<span class="mr-[0.5em] inline-block last:mr-0">{{ $chunk }}</span>@endforeach</code>
                        </li>
                        <li>
                            <form action="/account/factor/confirm" method="post" class="flex flex-col gap-3">
                                @csrf
                                <h3 class="text-sm font-medium">2. Type the code the app shows</h3>
                                <input type="hidden" name="factorId" value="{{ $enrolment['factorId'] }}">
                                @include('auth.code-field', ['error' => $confirm['error'] ?? null])
                                <button type="submit" class="{{ Ui::button('primary', 'base', 'self-start') }}">Finish setting up</button>
                            </form>
                        </li>
                    </ol>
                @elseif ($mayChange)
                    <form action="/account/factor/start" method="post" class="flex flex-col gap-3">
                        @csrf
                        @isset($enrol['error'])<p role="alert" class="text-sm text-red-400">{{ $enrol['error'] }}</p>@endisset
                        <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start') }}">{{ $authenticators === [] ? 'Set up an authenticator' : 'Add a spare authenticator' }}</button>
                    </form>
                @endif
            </section>
        @endif

        <section id="runner-keys" aria-labelledby="runner-keys-heading" class="{{ $card }} scroll-mt-24">
            <h2 id="runner-keys-heading" class="{{ $heading }}">Replay runner keys</h2>
            <p class="text-sm text-neutral-400">A replay runner is a program you leave running on a spare computer. It plays back replays that have no analysis and sends the results here. Give each computer its own key.</p>
            <p class="text-sm text-neutral-400">The easiest way to get a key is to run <code class="font-mono text-neutral-200">coilbox-runner login</code> on that computer. It shows a code, which you enter on <a href="/add-runner" class="{{ Ui::LINK }}">Add a replay runner</a>, and the runner gets its key by itself. If you cannot run that, make a key here and copy it to the runner.</p>
            @if ($newRunnerKey)
                <div role="status" class="{{ $success }} flex flex-col gap-2">
                    <p>Copy this key now. The hub does not keep it and cannot show it again.</p>
                    <code class="select-all self-start break-all rounded bg-neutral-900 px-3 py-2 font-mono text-base text-neutral-100">{{ $newRunnerKey }}</code>
                </div>
            @endif
            @if ($runnerKeys !== [])
                <ul class="flex flex-col divide-y divide-neutral-800">
                    @foreach ($runnerKeys as $key)
                        <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-3 text-sm first:pt-0 last:pb-0">
                            <span class="min-w-0">
                                <span class="break-all">{{ $key['label'] }}</span>
                                <span class="block text-neutral-400">Made <x-ui.date-time :value="$key['created_at']" />. @if ($key['last_used_at']) Last used <x-ui.date-time :value="$key['last_used_at']" />. @else Never used. @endif</span>
                            </span>
                            <form action="/account/runner-keys/revoke" method="post">
                                @csrf
                                <input type="hidden" name="id" value="{{ $key['id'] }}">
                                <button type="submit" class="{{ Ui::button('destructive', 'sm') }}">Revoke<span class="sr-only"> {{ $key['label'] }}</span></button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-neutral-400">You have no runner keys.</p>
            @endif
            <form action="/account/runner-keys" method="post" class="flex flex-col gap-3">
                @csrf
                <label class="flex flex-col gap-2">
                    <span class="text-sm text-neutral-400">Name for this computer</span>
                    <input name="label" required maxlength="100" autocomplete="off" spellcheck="false" @isset($runnerKeyError) aria-invalid="true" aria-describedby="runner-key-error" @endisset class="{{ Ui::FIELD }} aria-invalid:border-red-500">
                </label>
                @isset($runnerKeyError)<p id="runner-key-error" role="alert" class="text-sm text-red-400">{{ $runnerKeyError }}</p>@endisset
                <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start') }}">Make a key</button>
            </form>
        </section>

        <section aria-labelledby="delete-heading" class="flex flex-col gap-4 rounded-md border border-red-950 bg-card p-5">
            <h2 id="delete-heading" class="{{ $heading }}">Delete your account</h2>
            <p class="text-sm text-neutral-400">This removes your account and everything you have published, including anything you had already withdrawn. Import links for those items stop working. You cannot undo it. Withdrawing a single item is different, and you can undo that.</p>
            <p class="text-sm text-neutral-400">If a moderator rejected a picture you uploaded for safety reasons, your display name and your username from the service you signed in with stay with that record, so it still says who uploaded it.</p>
            @if ($published > 0)<p class="text-sm text-neutral-300">{{ $published }} {{ $published === 1 ? 'item' : 'items' }} will go with it.</p>@endif
            <form action="/account/delete" method="post" class="flex flex-col gap-3">
                @csrf
                <label class="flex flex-col gap-2">
                    <span class="text-sm text-neutral-400">To confirm, type <span class="text-neutral-100">{{ $name }}</span></span>
                    <input name="confirm" required autocomplete="off" spellcheck="false" @isset($delete['error']) aria-invalid="true" aria-describedby="delete-error" @endisset class="{{ Ui::FIELD }} aria-invalid:border-red-500">
                </label>
                @isset($delete['error'])<p id="delete-error" role="alert" class="text-sm text-red-400">{{ $delete['error'] }}</p>@endisset
                <button type="submit" class="{{ Ui::button('destructive', 'base', 'self-start') }}">Delete everything</button>
            </form>
        </section>
    </div>
</main>
@endsection
