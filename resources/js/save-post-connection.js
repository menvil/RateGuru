// A Save button (SavePostButton) whose press got no answer, the connection having dropped, says so beside itself
// until it is pressed again or hears from the site otherwise — the post saved from its other button, the card's or the
// open panel's: Livewire tells of a request that never came back by nothing at all, and the button just went back to
// how it was. It is never sent again by itself. The press may have reached the site before the connection went, and
// the person decides whether to press again. That is safe either way: the button asks for what it shows, Save or
// Unsave, never for a flip, so pressing it twice for the same thing saves or unsaves once.
//
// One watcher for every Save button on the page, rather than one each: a watcher a button set up would be kept for
// as long as the page is, long after the card it was on.
window.Livewire.interceptAction(({ action, onSend, onSuccess, onFailure }) => {
    if (action.component.name !== 'posts.save-post-button') {
        return;
    }

    const tell = (unanswered) => action.component.el.dispatchEvent(new CustomEvent('rg-save-post-connection', { detail: { unanswered } }));

    onSuccess(() => tell(false));

    if (action.name === 'toggle') {
        onSend(() => tell(false));
        onFailure(() => tell(true));
    }
});
