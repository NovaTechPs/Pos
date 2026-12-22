@php $invoiceLocked = $this->invoiceIsLocked(); @endphp

        <div class="pos-payment-actions pos-invoice-actions grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-7">


            {{-- حفظ --}}

            <button
                type="button"
                wire:click="saveOrEditInvoice"
                aria-keyshortcuts="F3"
                @disabled(empty($cart) && !$invoiceLocked)
                class="rounded-lg bg-wp-navy px-1.5 py-2.5 text-xs font-black text-white shadow-sm transition hover:bg-wp-navy-soft disabled:bg-(--ui-border) disabled:text-(--ui-text-muted)"
            >

                <span class="block">
                    {{ $invoiceLocked ? 'تعديل' : 'حفظ' }}
                </span>

                <kbd class="mt-1 inline-block rounded bg-white/15 px-1 py-0.5 text-xs">
                    F3
                </kbd>

            </button>



            {{-- طباعة / حفظ وطباعة --}}

            <button
                type="button"
                x-on:click="saveAndPrint()"
                aria-keyshortcuts="F6"
                x-bind:disabled="printInProgress || {{ empty($cart) ? 'true' : 'false' }}"
                title="{{ $invoiceLocked ? 'طباعة الفاتورة القديمة' : 'حفظ الفاتورة وطباعة' }}"
                class="rounded-lg px-1.5 py-2.5 text-xs font-black text-white shadow-sm transition disabled:bg-(--ui-border) disabled:text-(--ui-text-muted)
                    {{
                        $isReturnMode
                            ? 'bg-(--ui-danger) hover:bg-(--ui-danger-hover)'
                            : 'bg-(--ui-success) hover:bg-(--ui-success-hover)'
                    }}"
            >

                <span class="block">
                    {{ $invoiceLocked ? 'طباعة' : 'حفظ وطباعة' }}
                </span>

                @if (!$invoiceLocked)
                    <kbd class="mt-1 inline-block rounded bg-black/20 px-1 py-0.5 text-xs">
                        F6
                    </kbd>
                @else
                    <span class="mt-1 block text-xs font-bold text-white/80">
                        الفاتورة محفوظة
                    </span>
                @endif

            </button>



            {{-- فاتورة جديدة --}}

            <button
                type="button"
                wire:click="clearCart"
                aria-keyshortcuts="F4"
                @disabled(empty($cart))
                class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-1.5 py-2.5 text-xs font-black text-(--ui-text-secondary) transition hover:bg-(--ui-surface-sunken) disabled:opacity-40"
            >

                <span class="block">
                    فاتورة جديدة
                </span>

                <kbd class="mt-1 inline-block rounded bg-(--ui-border) px-1 py-0.5 text-xs">
                    F4
                </kbd>

            </button>



            {{-- PDF --}}

            <button
                type="button"
                wire:click="downloadInvoicePdf"
                class="rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-1.5 py-2.5 text-xs font-black text-(--ui-danger-text) transition hover:bg-(--ui-danger-soft)"
                title="إنشاء PDF للفاتورة"
            >

                <span class="block">
                    <flux:icon.document-arrow-down class="inline size-4 align-text-bottom" aria-hidden="true" /> PDF
                </span>

                <span class="mt-1 block text-xs font-bold text-(--ui-danger-text)">
                    فاتورة
                </span>

            </button>



            {{-- نسخ الفاتورة --}}

            <button
                type="button"
                wire:click="copyLoadedInvoice"
                @disabled(empty($cart))
                title="نسخ الفاتورة إلى فاتورة جديدة"
                class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-1.5 py-2.5 text-xs font-black text-(--ui-primary-text) transition hover:bg-(--ui-primary-soft) disabled:opacity-40"
            >
                <span class="block"><flux:icon.document-duplicate class="inline size-4 align-text-bottom" aria-hidden="true" /> نسخ</span>
                <span class="mt-1 block text-xs font-bold text-(--ui-primary-text)">فاتورة جديدة</span>
            </button>



            {{-- عرض سعر: يُحفظ طلبيةً للزبون في «الطلبيات» لا فاتورةً، والفاتورة المحفوظة تُحوَّل إليه --}}

            <button
                type="button"
                @if ($invoiceLocked)
                wire:click="openConvertToQuote"
                @else
                wire:click="saveAsQuote"
                wire:confirm="حفظ الأصناف كعرض سعر؟ تُحفظ طلبيةً للزبون في «الطلبيات»، ولا تتحرك البضاعة ولا رصيد الزبون حتى تُرسل فاتورةً. خصم الفاتورة والتوصيل لا يُحفظان في الطلبية."
                @endif
                wire:loading.attr="disabled"
                @disabled(empty($cart) || $isReturnMode)
                title="{{ $invoiceLocked ? 'تحويل الفاتورة المحفوظة إلى عرض سعر' : 'حفظ الفاتورة كعرض سعر: طلبية للزبون لا فاتورة' }}"
                class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-1.5 py-2.5 text-xs font-black text-(--ui-primary-text) transition hover:bg-(--ui-primary-soft) disabled:opacity-40"
            >
                <span class="block"><flux:icon.document-text class="inline size-4 align-text-bottom" aria-hidden="true" /> عرض سعر</span>
                <span class="mt-1 block text-xs font-bold text-(--ui-primary-text)">{{ $invoiceLocked ? 'تحويل الفاتورة' : 'حفظ كطلبية' }}</span>
            </button>



            {{-- واتساب --}}

            <button
                type="button"
                x-on:click="window.__posWhatsAppWindow = window.posSharesInvoiceFile?.() ? null : window.open('about:blank', '_blank')"
                wire:click="sendInvoiceWhatsApp"
                wire:loading.attr="disabled"
                title="حفظ الفاتورة أولاً ثم إرسال ملف PDF عبر واتساب"
                class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) px-1.5 py-2.5 text-xs font-black text-(--ui-success-text) transition hover:bg-(--ui-success-soft) disabled:opacity-50"
            >
                <span class="block"><flux:icon.chat-bubble-left-right class="inline size-4 align-text-bottom" aria-hidden="true" /> واتساب</span>
                <span class="mt-1 block text-xs font-bold text-(--ui-success-text)">حفظ وإرسال</span>
            </button>



        </div>
