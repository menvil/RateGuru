import { describe, expect, it } from 'vitest';
import { adminUiKit, kitMatches } from '../../../resources/js/admin/admin-ui-kit.js';
import { component } from '../support.js';

// The kit's elements' search texts as the Dev UI kit passes them: name, ID and what each is used for.
const ALL = ['Button BTN-01 actions', 'Row menu TBL-04 a row’s other actions', 'Toast FB-02 feedback'];

describe('the Dev UI kit’s index', () => {
    it('lists every element while the search is blank, and those holding what is typed', () => {
        expect(kitMatches('Button BTN-01 actions', '  ')).toBe(true);
        expect(kitMatches('Button BTN-01 actions', ' btn-01 ')).toBe(true);
        expect(kitMatches('Button BTN-01 actions', 'toast')).toBe(false);
    });

    it('says whether anything in the kit matches the search', () => {
        const kit = component(adminUiKit({ all: ALL }));

        expect(kit.anyMatch).toBe(true);

        kit.q = 'TOAST';
        expect([kit.anyMatch, kit.matches(ALL[2]), kit.matches(ALL[0])]).toEqual([true, true, false]);

        kit.q = 'chart';
        expect(kit.anyMatch).toBe(false);
    });
});
