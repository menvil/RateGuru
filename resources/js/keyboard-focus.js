// Whether the page is being gone over with the keyboard: `data-keyboard` on <html>, from the first Tab to the next
// press of a pointer. A frame around what has the focus is drawn only then (resources/css/site/keyboard-focus.css):
// the browser's own :focus-visible draws it also where a script or a link to a part of the page put the focus, for
// someone who never touched the keyboard.

const root = document.documentElement;
let keyboard = false;

function gone(byKeyboard) {
    keyboard = byKeyboard;
    root.toggleAttribute('data-keyboard', keyboard);
}

document.addEventListener('keydown', (event) => event.key === 'Tab' && gone(true), true);
document.addEventListener('pointerdown', () => gone(false), true);
// A page wire:navigate brings may come with an <html> of its own.
document.addEventListener('livewire:navigated', () => gone(keyboard));
