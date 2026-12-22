// A Save button (SavePostButton) whose press got no answer, the connection having dropped, says so beside itself
// until it is pressed again: Livewire tells of a request that never came back by nothing at all, and the button just
// went back to how it was. It is never sent again by itself. The press may have reached the site before the
// connection went, and the person decides whether to press again. That is safe either way: the button asks for what
// it shows, Save or Unsave, never for a flip, so pressing it twice for the same thing saves or unsaves once.
//
// One watcher for every Save button on the page, rather than one each: a watcher a button set up would be kept for
// as long as the page is, long after the card it was on.
window.Livewire.interceptAction(({ action, onSend, onFailure }) => {
    if (action.name !== 'toggle' || action.component.name !== 'posts.save-post-button') {
        return;
    }

    onSend(() => action.component.el.dispatchEvent(new CustomEvent('rg-save-post-sent')));
    onFailure(() => action.component.el.dispatchEvent(new CustomEvent('rg-save-post-unanswered')));
});
