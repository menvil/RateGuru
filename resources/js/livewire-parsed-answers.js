// Livewire draws each answer from the server by parsing its HTML into an
// element of its own, one that never joins the page, and morphing the page's
// elements to match it. In Chrome, an <img> with a srcset that was parsed there
// is listened to for changes of the window's size from then on, and only
// taking it, or an element around it, out of the element it was parsed into
// ends that. Livewire drops the parsed answer without taking anything out, so
// every image in it stayed alive, and through it the whole answer: each post
// opened and closed on the feed left its panel, and in the feed's column view
// the feed as well, behind in memory, ~20,000 DOM nodes a time.
//
// Once the morph is done, the element the answer was parsed into is emptied:
// its images stop listening, and the browser can collect all of it. Nothing on
// the page changes, since the morph copies what it needs and never moves the
// parsed answer's own nodes into the page; an answer that is in the page, which
// Livewire never hands over, is left alone.
const parsedAnswers = new WeakMap();

window.Livewire.hook('morph', ({ el, toEl }) => {
    parsedAnswers.set(el, toEl);
});

window.Livewire.hook('morphed', ({ el }) => {
    const answer = parsedAnswers.get(el);

    parsedAnswers.delete(el);

    if (answer !== undefined && !answer.isConnected) {
        answer.parentNode?.replaceChildren();
    }
});
