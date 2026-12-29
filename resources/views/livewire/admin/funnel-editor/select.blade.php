{{-- What a step of the funnel editor is narrowed to by one of a list: its label is for assistive technology, the choices say it on screen. --}}
<label class="rg-admin-sr-only" for="{{ $field }}-{{ $name }}">{{ $label }}</label>
<select id="{{ $field }}-{{ $name }}" class="rg-admin-condition__select" wire:model.live="{{ $path }}.{{ $name }}" wire:key="{{ $field }}-{{ $name }}">
    @foreach ($options as $value => $text)
        <option value="{{ $value }}" wire:key="{{ $field }}-{{ $name }}-{{ $value }}" @selected((string) $value === $step[$name])>{{ $text }}</option>
    @endforeach
    @if ($step[$name] !== '' && ! array_key_exists($step[$name], $options))
        <option value="{{ $step[$name] }}" wire:key="{{ $field }}-{{ $name }}-{{ $step[$name] }}" selected>No longer offered: {{ $step[$name] }}</option>
    @endif
</select>
