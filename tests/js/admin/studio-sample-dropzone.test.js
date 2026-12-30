import { describe, expect, it } from 'vitest';
import { studioSampleDropzone } from '../../../resources/js/admin/studio-sample-dropzone.js';
import { component } from '../support.js';

describe('the sample library’s drop zone', () => {
    it('starts with nothing dragged over it and nothing on its way', () => {
        const zone = component(studioSampleDropzone());

        expect([zone.dragging, zone.uploading]).toEqual([false, false]);
    });

    it('says while files are on their way, and tells the drawer’s Read to wait', () => {
        const zone = component(studioSampleDropzone());

        zone.busy(true);
        expect(zone.uploading).toBe(true);
        expect(zone.$dispatch).toHaveBeenLastCalledWith('studio-samples-uploading', { uploading: true });

        zone.busy(false);
        expect(zone.uploading).toBe(false);
        expect(zone.$dispatch).toHaveBeenLastCalledWith('studio-samples-uploading', { uploading: false });
    });
});
