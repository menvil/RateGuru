/*
 * The drop zone of the sample library's Add samples (filament.pages.studio-sample-library.add): files dropped on it
 * or picked are uploaded to the page, and while any is on its way it says so. Read, in the drawer's footer, waits for
 * every upload: it is told by a window event (studio-samples-uploading).
 */
export const studioSampleDropzone = () => ({
    dragging: false,
    uploading: false,
    busy(uploading) {
        this.uploading = uploading;
        this.$dispatch('studio-samples-uploading', { uploading });
    },
});
