// Runs `register` with Alpine before Alpine draws the page. An admin script is a module: it runs once the page is
// parsed, after Livewire's own script has set window.Alpine and before DOMContentLoaded, when Livewire starts Alpine —
// so Alpine is there to register with. alpine:init is the net for a page where it is not yet.
export function onAlpine(register) {
    window.Alpine ? register(window.Alpine) : document.addEventListener('alpine:init', () => register(window.Alpine), { once: true });
}
