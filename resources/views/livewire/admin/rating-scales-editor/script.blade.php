{{--
    The browser's side of a question's regional scales (RatingScalesEditor):
    the map, which shows how one vote for the option picked counts in every
    other scale, and the drawer's ruler, whose handles move a scale's bounds
    over the question's own options by a tenth of one — dragged, or with the
    arrow keys. A vote is shared by how much of its stretch each option
    covers (docs/rating/configurable-voting.md, "Regional scales"); the same
    arithmetic as RatingScaleLine, so what is drawn is what is counted.

    The ruler writes the bounds into the draft as they move, without a
    request: they go with Save. Registered once, before Alpine starts.
--}}
<script>
    (() => {
        const overlap = (from, to, otherFrom, otherTo) => Math.max(0, Math.min(to, otherTo) - Math.max(from, otherFrom)) / (to - from);
        const fixed = (number, places) => String(Number(Number(number).toFixed(places)));

        const register = () => {
            window.Alpine.data('rgAdminScaleMap', (rows, length) => ({
                rows,
                length,
                pickedAt: { row: (rows[1] ?? rows[0]).id, index: 0 },
                fixed,
                get ticks() {
                    return Array.from({ length: this.length + 1 }, (_, tick) => tick);
                },
                get picked() {
                    const row = this.rows.find((each) => each.id === this.pickedAt.row) ?? this.rows[0];

                    return { row, option: row.options[this.pickedAt.index] ?? row.options[0] };
                },
                get others() {
                    return this.rows.filter((row) => row.id !== this.picked.row.id);
                },
                isPicked(row, index) {
                    return row.id === this.picked.row.id && index === this.pickedAt.index;
                },
                pick(row, index) {
                    this.pickedAt = { row: row.id, index };
                },
                share(row, option) {
                    const picked = this.picked.option;

                    return row.id === this.picked.row.id ? 0 : overlap(picked.from, picked.to, option.from, option.to);
                },
                segmentStyle(option, share) {
                    return `left: ${(option.from / this.length) * 100}%; width: ${((option.to - option.from) / this.length) * 100}%; --rg-admin-scale-share: ${share}`;
                },
                readAs(row) {
                    return row.options
                        .map((option) => [option.label, this.share(row, option)])
                        .filter(([, share]) => share > 0.004)
                        .map(([label, share]) => `${label} ${fixed(share, 2)}`)
                        .join(' · ');
                },
            }));

            window.Alpine.data('rgAdminScaleRuler', (config) => ({
                length: config.length,
                own: config.own,
                cast: config.cast,
                locked: config.locked,
                step: 0.1,
                fixed,
                get options() {
                    return this.$wire.draftOptions ?? [];
                },
                get ticks() {
                    return Array.from({ length: this.length + 1 }, (_, tick) => tick);
                },
                from(index) {
                    return index === 0 ? 0 : Number(this.options[index - 1].to);
                },
                to(index) {
                    return index === this.options.length - 1 ? this.length : Number(this.options[index].to);
                },
                setEnd(index, value) {
                    if (this.locked || index >= this.options.length - 1) {
                        return;
                    }

                    const lowest = this.from(index) + this.step;
                    const highest = this.to(index + 1) - this.step;
                    let end = Math.round(value / this.step) * this.step;
                    end = Math.round(Math.min(highest, Math.max(lowest, end)) * 10000) / 10000;

                    if (Math.abs(end - this.to(index)) > 1e-9) {
                        this.$wire.draftOptions[index].to = end;
                    }
                },
                nudge(index, by) {
                    this.setEnd(index, this.to(index) + by);
                },
                drag(index, event) {
                    if (this.locked) {
                        return;
                    }

                    event.preventDefault();
                    event.currentTarget.focus();
                    const track = this.$refs.track;
                    const move = (moved) => {
                        const box = track.getBoundingClientRect();
                        this.setEnd(index, ((moved.clientX - box.left) / box.width) * this.length);
                    };
                    const stop = () => {
                        window.removeEventListener('pointermove', move);
                        window.removeEventListener('pointerup', stop);
                        window.removeEventListener('pointercancel', stop);
                    };
                    window.addEventListener('pointermove', move);
                    window.addEventListener('pointerup', stop);
                    window.addEventListener('pointercancel', stop);
                },
                segmentStyle(index) {
                    return `left: ${(this.from(index) / this.length) * 100}%; width: ${((this.to(index) - this.from(index)) / this.length) * 100}%`;
                },
                handleStyle(index) {
                    return `left: ${(this.to(index) / this.length) * 100}%`;
                },
                stretch(index) {
                    return `${fixed(this.from(index), 1)}–${fixed(this.to(index), 1)}`;
                },
                sharesOf(index) {
                    return this.own
                        .map((label, own) => [label, overlap(this.from(index), this.to(index), own, own + 1)])
                        .filter(([, share]) => share > 0.004)
                        .map(([label, share]) => `${label} ${fixed(share, 2)}`)
                        .join(' · ');
                },
                // Whether the draft keeps the scale's options as they are, only moved: the votes cast for them then move too.
                get sameOptions() {
                    return this.cast.length > 0
                        && this.options.length === this.cast.length
                        && this.options.every((option, index) => Number(option.id) === this.cast[index].id);
                },
                // The question's own options whose votes from this scale the moved bounds change: before and after.
                get effect() {
                    if (! this.sameOptions) {
                        return [];
                    }

                    return this.own
                        .map((label, own) => {
                            let before = 0;
                            let after = 0;

                            this.cast.forEach((option, index) => {
                                before += option.votes * overlap(option.from, option.to, own, own + 1);
                                after += option.votes * overlap(this.from(index), this.to(index), own, own + 1);
                            });

                            return { label, before, after };
                        })
                        .filter((row) => Math.abs(row.after - row.before) >= 0.05)
                        .map((row) => `${row.label}: ${fixed(row.before, 1)} → ${fixed(row.after, 1)}`);
                },
            }));
        };

        if (window.Alpine) {
            register();
        } else {
            document.addEventListener('alpine:init', register, { once: true });
        }
    })();
</script>
