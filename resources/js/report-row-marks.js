/**
 * Ticks («✓») on report rows: a ticked row is coloured so it stands out while reviewing a statement
 * or a list of invoices. Ticks are kept in this browser per report (and per account for a statement),
 * so they survive the automatic refresh and reloading the page.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('reportRowMarks', (storageKey) => ({
        selectedRow: null,
        marks: {},

        init() {
            try {
                this.marks = JSON.parse(window.localStorage.getItem(storageKey) || '{}') || {};
            } catch (error) {
                this.marks = {};
            }
        },

        isMarked(id) {
            return this.marks[id] === true;
        },

        toggleMark(id) {
            if (this.marks[id]) {
                delete this.marks[id];
            } else {
                this.marks[id] = true;
            }
            this.marks = { ...this.marks };

            try {
                window.localStorage.setItem(storageKey, JSON.stringify(this.marks));
            } catch (error) {
                // Private windows may block storage: the ticks still work until the page is left.
            }
        },
    }));
});
