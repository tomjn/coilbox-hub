@props(['for', 'protocol' => null, 'tls' => null, 'selfSigned' => false])
{{-- How to connect to one lobby server address (#835): its protocol, its TLS
     and whether its certificate is self-signed. The caller supplies the form
     and the button. `for` names the address to a screen reader. --}}
@use('App\Domain\Replays\LobbyServerPages')
@use('App\Support\Ui')
<div class="flex flex-wrap items-end gap-3">
    @foreach (['protocol' => ['Protocol', LobbyServerPages::PROTOCOLS, $protocol], 'tls' => ['TLS', LobbyServerPages::TLS, $tls]] as $field => [$name, $options, $current])
        <label class="flex min-w-0 flex-1 basis-44 flex-col gap-1 text-neutral-300">{{ $name }}<span class="sr-only"> for {{ $for }}</span>
            <select name="{{ $field }}" class="{{ Ui::FIELD }}">
                <option value="">Not given</option>
                @foreach ($options as $key => $option)
                    <option value="{{ $key }}" @selected($current === $key)>{{ $option }}</option>
                @endforeach
            </select>
        </label>
    @endforeach
    <label class="flex items-center gap-2 py-2 text-neutral-300">
        <input type="checkbox" name="self_signed" value="1" @checked($selfSigned) class="size-6 shrink-0">
        <span>Self-signed certificate<span class="sr-only"> for {{ $for }}</span></span>
    </label>
</div>
