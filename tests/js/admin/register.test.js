import { describe, expect, it, vi } from 'vitest';
import { onAlpine } from '../../../resources/js/admin/register.js';
import { stubAlpine } from '../support.js';

describe('registering with Alpine', () => {
    it('registers at once when Livewire has set Alpine up already', () => {
        stubAlpine();
        const register = vi.fn();

        onAlpine(register);

        expect(register).toHaveBeenCalledWith(window.Alpine);
    });

    it('waits for alpine:init on a page where Alpine is not there yet, and registers once', () => {
        const register = vi.fn();

        onAlpine(register);
        expect(register).not.toHaveBeenCalled();

        stubAlpine();
        document.dispatchEvent(new Event('alpine:init'));
        document.dispatchEvent(new Event('alpine:init'));

        expect(register).toHaveBeenCalledTimes(1);
        expect(register).toHaveBeenCalledWith(window.Alpine);
    });
});
