{{-- One of the things who enters a funnel is narrowed by, in its editor. Each choice is keyed: what is offered, and in which order, changes with what is chosen, and the one chosen stays chosen. --}}
<div class="rg-admin-field" wire:key="{{ $id }}-who-{{ $name }}">
    <label class="rg-admin-label" for="{{ $id }}-{{ $name }}">{{ $label }}</label>
    <select id="{{ $id }}-{{ $name }}" class="rg-admin-condition__select" wire:model.live="audience.{{ $name }}">
        @foreach ($options as $value => $text)
            <option value="{{ $value }}" wire:key="{{ $id }}-{{ $name }}-{{ $value }}" @selected((string) $value === $this->audience[$name])>{{ $text }}</option>
        @endforeach
        @if ($this->audience[$name] !== '' && ! array_key_exists($this->audience[$name], $options))
            <option value="{{ $this->audience[$name] }}" wire:key="{{ $id }}-{{ $name }}-{{ $this->audience[$name] }}" selected>No longer offered: {{ $this->audience[$name] }}</option>
        @endif
    </select>
</div>
