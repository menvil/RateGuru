// A Save button (SavePostButton) whose press got no answer, the connection having dropped, says so beside itself
// until it is pressed again or hears from the site otherwise — the post saved from its other button, the card's or the
// open panel's: Livewire tells of a request that never came back by nothing at all, and the button just went back to
// how it was. It is never sent again by itself. The press may have reached the site before the connection went, and
// the person decides whether to press again. That is safe either way: the button asks for what it shows, Save or
// Unsave, never for a flip, so pressing it twice for the same thing saves or unsaves once.
//
// One watcher for every Save button on the page, rather than one each: a watcher a button set up would be kept for
// as long as the page is, long after the card it was on.
//
// Told only of a request that got no answer at all. A connection that drops while an answer is being read is not:
// Livewire (4.4) catches only the request itself, and a failure reading the answer reaches no watcher, so the button
// then stays as it was with nothing said. A Save answer is a few kilobytes, which makes that rarer, not impossible.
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
