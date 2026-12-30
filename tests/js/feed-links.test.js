import { beforeEach, describe, expect, it } from 'vitest';
import { html, load } from './support.js';

const at = (address) => window.history.replaceState(null, '', address);

const link = (href, part) => html(`<a href="${href}" data-feed-part="${part}"><span>tag</span></a>`);

const press = (element, type = 'pointerdown') => element.dispatchEvent(new Event(type, { bubbles: true }));

const query = (anchor) => Object.fromEntries([...new URL(anchor.href).searchParams]);

describe('feed-links', () => {
    beforeEach(async () => {
        await load('feed-links');
    });

    it("keeps the feed's other parts when a tag inside a post changes one", () => {
        at('/?sort=top&category=cars&page=3');
        const tag = link('/?tag=red', 'tag');

        press(tag);

        expect(query(tag)).toEqual({ sort: 'top', category: 'cars', tag: 'red' });
    });

    it('replaces the part the link changes rather than adding to it', () => {
        at('/?tag=blue&sort=new');
        const tag = link('/?tag=red', 'tag');

        press(tag);

        expect(query(tag)).toEqual({ sort: 'new', tag: 'red' });
    });

    it('keeps no empty part, no page and nothing the feed does not read', () => {
        at('/?search=&ratings=4&page=2&mode=all&utm_source=x');
        const category = link('/?category=cars', 'category');

        press(category);

        expect(query(category)).toEqual({ ratings: '4', category: 'cars' });
    });

    it('keeps a part named as a list, under its own name', () => {
        at('/?ratings[]=4&ratings[]=5&tag=old');
        const tag = link('/?tag=red', 'tag');

        press(tag);

        expect(new URL(tag.href).searchParams.getAll('ratings[]')).toEqual(['4', '5']);
        expect(new URL(tag.href).searchParams.get('tag')).toBe('red');
    });

    it('takes the link’s own list in place of the one on the page', () => {
        at('/?tag[]=old&sort=top');
        const tag = link('/?tag[]=red&tag[]=blue', 'tag');

        press(tag);

        expect(new URL(tag.href).searchParams.getAll('tag[]')).toEqual(['red', 'blue']);
        expect(new URL(tag.href).searchParams.get('sort')).toBe('top');
    });

    it('changes nothing on a link that leads off the feed', () => {
        at('/?sort=top');
        const elsewhere = link('/posts/5?tag=red', 'tag');

        press(elsewhere);

        expect(elsewhere.getAttribute('href')).toBe('/posts/5?tag=red');
    });

    it('changes nothing on a link to another site', () => {
        at('/?sort=top');
        const away = link('https://elsewhere.example/?tag=red', 'tag');

        press(away);

        expect(away.href).toBe('https://elsewhere.example/?tag=red');
    });

    it.each(['keydown', 'click'])('does it on a %s too, from inside the link', (type) => {
        at('/?sort=top');
        const tag = link('/?tag=red', 'tag');

        press(tag.querySelector('span'), type);

        expect(query(tag)).toEqual({ sort: 'top', tag: 'red' });
    });

    it('leaves alone a link that names no part', () => {
        at('/?sort=top');
        const plain = html('<a href="/?tag=red">tag</a>');

        press(plain);

        expect(plain.getAttribute('href')).toBe('/?tag=red');
    });
});
