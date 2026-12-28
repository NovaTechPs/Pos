/**
 * Barcode fields of the product form. A scanner sends barcodes faster than the server can add
 * an empty field, so whatever is scanned while a new field is on its way is held back and typed
 * into that field once it arrives, instead of piling up in the field of the previous barcode.
 *
 * Repeated barcodes are reported while they are entered: one already in this form is taken out
 * of its field again, and one that belongs to another product is named with that product.
 */
window.productBarcodeFields = function (wire) {
    return {
        waitingForField: false,
        held: '',
        repeated: '',
        /** Barcodes already looked up: the product each one belongs to, or null when it is free. */
        owners: {},

        init() {
            this.$watch(() => JSON.stringify([wire.product_id, this.values()]), () => this.lookUpSoon());
            this.lookUpSoon();
        },

        destroy() {
            clearTimeout(this.lookUpTimer);
            clearTimeout(this.repeatedTimer);
        },

        values() {
            return Object.values(wire.barcodes ?? {}).map(barcode => String(barcode ?? '').trim()).filter(barcode => barcode !== '');
        },

        warnings() {
            const values = this.values();
            const unique = [...new Set(values)];

            return [
                ...(this.repeated === '' ? [] : [`الباركود ${this.repeated} مُدخل مسبقاً في هذا المنتج، ولم تتم إضافته مرة ثانية.`]),
                ...unique.filter(barcode => values.indexOf(barcode) !== values.lastIndexOf(barcode))
                    .map(barcode => `الباركود ${barcode} مكرر في هذا المنتج.`),
                ...unique.filter(barcode => this.owners[barcode])
                    .map(barcode => `الباركود ${barcode} مستخدم في منتج آخر: ${this.owners[barcode]}`),
            ];
        },

        lookUpSoon() {
            clearTimeout(this.lookUpTimer);
            this.lookUpTimer = setTimeout(() => this.lookUp(), 300);
        },

        async lookUp() {
            const values = this.values();
            // Saving or opening another product changes which barcodes are free.
            if (values.length === 0 || this.lookedUpFor !== wire.product_id) {
                this.owners = {};
                this.lookedUpFor = wire.product_id;
            }

            const owners = this.owners;
            const unknown = [...new Set(values)].filter(barcode => !(barcode in owners)).slice(0, 50);
            if (unknown.length === 0) {
                return;
            }

            try {
                const taken = await this.takenBarcodes(unknown);
                unknown.forEach(barcode => { owners[barcode] = null; });
                taken.forEach(({ barcode, product }) => { owners[barcode] = product; });
                if (owners !== this.owners) {
                    return;
                }
                if (taken.length > 0) {
                    this.beep();
                }
                if (unknown.length === 50) {
                    this.lookUpSoon();
                }
            } catch {
                // Saving checks the barcodes again, so a failed lookup only loses the early warning.
            }
        },

        /** Not a Livewire call: overlapping with a new field, its older state would erase fast scans. */
        async takenBarcodes(barcodes) {
            const query = new URLSearchParams(barcodes.map(barcode => ['barcodes[]', barcode]));
            if (wire.product_id) {
                query.set('product', wire.product_id);
            }

            const response = await fetch(`${this.$root.dataset.takenBarcodesUrl}?${query}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            return response.json();
        },

        isRepeated(input) {
            const barcode = String(input.value ?? '').trim();

            return this.inputs().some(other => other !== input && String(other.value ?? '').trim() === barcode);
        },

        rejectRepeated(input) {
            this.repeated = String(input.value).trim();
            clearTimeout(this.repeatedTimer);
            this.repeatedTimer = setTimeout(() => { this.repeated = ''; }, 8000);
            input.value = '';
            input.dispatchEvent(new Event('input', { bubbles: true }));
            this.beep();
            this.typeHeld(input);
        },

        beep() {
            try {
                const context = new (window.AudioContext || window.webkitAudioContext)();
                const tone = context.createOscillator();
                const volume = context.createGain();
                tone.type = 'square';
                tone.frequency.value = 220;
                volume.gain.value = 0.15;
                tone.connect(volume).connect(context.destination);
                tone.onended = () => context.close();
                tone.start();
                tone.stop(context.currentTime + 0.3);
            } catch {
                // The written warning is enough where sound is not available.
            }
        },

        inputs() {
            return [...this.$root.querySelectorAll('[data-product-barcode-cell] input')];
        },

        focusBarcode(index, attempt = 0) {
            const input = this.inputs()[index];
            if (!input) {
                if (attempt < 100) {
                    setTimeout(() => this.focusBarcode(index, attempt + 1), 50);
                } else {
                    this.stopWaiting();
                }

                return;
            }

            input.scrollIntoView({ block: 'nearest' });
            input.focus();
            this.waitingForField = false;
            this.typeHeld(input);
        },

        stopWaiting() {
            this.waitingForField = false;
            this.held = '';
        },

        typeHeld(input) {
            if (this.held === '') {
                return;
            }

            const end = this.held.indexOf('\n');
            const barcode = end < 0 ? this.held : this.held.slice(0, end);
            this.held = end < 0 ? '' : this.held.slice(end + 1);
            input.value = String(input.value ?? '') + barcode;
            input.dispatchEvent(new Event('input', { bubbles: true }));

            if (end >= 0 && input.value.trim() !== '') {
                this.moveOn(input);
            }
        },

        moveOn(input) {
            if (this.isRepeated(input)) {
                this.rejectRepeated(input);

                return;
            }

            const inputs = this.inputs();
            const current = inputs.indexOf(input);
            const empty = inputs.findIndex((other, index) => index !== current && String(other.value ?? '').trim() === '');
            if (empty >= 0) {
                this.focusBarcode(empty);

                return;
            }

            this.waitingForField = true;
            Promise.resolve(wire.addBarcodeField()).catch(() => this.stopWaiting());
        },

        onKey(event) {
            if (!this.inputs().includes(event.target)) {
                return;
            }

            if (this.waitingForField) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    event.stopPropagation();
                    this.held += '\n';
                } else if (event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
                    event.preventDefault();
                    this.held += event.key;
                }

                return;
            }

            if (event.key !== 'Enter') {
                return;
            }

            event.preventDefault();
            if (String(event.target.value ?? '').trim() !== '') {
                // The form's own Enter would move to the field after the barcodes and lose the next scan.
                event.stopPropagation();
                this.moveOn(event.target);
            }
        },
    };
};
