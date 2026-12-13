@php $invoiceLocked = $this->invoiceIsLocked(); @endphp

        <div class="pos-payment-actions pos-invoice-actions grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-7">


            {{-- حفظ --}}

            <button
                type="button"
                wire:click="saveOrEditInvoice"
                aria-keyshortcuts="F3"
                @disabled(empty($cart) && !$invoiceLocked)
                class="rounded-xl bg-slate-900 px-1.5 py-2.5 text-xs font-black text-white shadow-sm transition hover:bg-slate-800 disabled:bg-slate-200 disabled:text-slate-400"
            >

                <span class="block">
                    {{ $invoiceLocked ? 'تعديل' : 'حفظ' }}
                </span>

                <kbd class="mt-1 inline-block rounded bg-slate-700 px-1 py-0.5 text-xs">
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
                class="rounded-xl px-1.5 py-2.5 text-xs font-black text-white shadow-sm transition disabled:bg-slate-200 disabled:text-slate-400
                    {{
                        $isReturnMode
                            ? 'bg-rose-600 hover:bg-rose-700'
                            : 'bg-emerald-600 hover:bg-emerald-700'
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
                class="rounded-xl border border-slate-200 bg-slate-50 px-1.5 py-2.5 text-xs font-black text-slate-600 transition hover:bg-slate-100 disabled:opacity-40"
            >

                <span class="block">
                    فاتورة جديدة
                </span>

                <kbd class="mt-1 inline-block rounded bg-slate-200 px-1 py-0.5 text-xs">
                    F4
                </kbd>

            </button>



            {{-- PDF --}}

            <button
                type="button"
                wire:click="downloadInvoicePdf"
                class="rounded-xl border border-red-200 bg-red-50 px-1.5 py-2.5 text-xs font-black text-red-700 transition hover:bg-red-100"
                title="إنشاء PDF للفاتورة"
            >

                <span class="block">
                    <flux:icon.document-arrow-down class="inline size-4 align-text-bottom" aria-hidden="true" /> PDF
                </span>

                <span class="mt-1 block text-xs font-bold text-red-600">
                    فاتورة
                </span>

            </button>



            {{-- نسخ الفاتورة --}}

            <button
                type="button"
                wire:click="copyLoadedInvoice"
                @disabled(empty($cart))
                title="نسخ الفاتورة إلى فاتورة جديدة"
                class="rounded-xl border border-violet-200 bg-violet-50 px-1.5 py-2.5 text-xs font-black text-violet-700 transition hover:bg-violet-100 disabled:opacity-40"
            >
                <span class="block"><flux:icon.document-duplicate class="inline size-4 align-text-bottom" aria-hidden="true" /> نسخ</span>
                <span class="mt-1 block text-xs font-bold text-violet-600">فاتورة جديدة</span>
            </button>



            {{-- عرض سعر: يُحفظ طلبيةً للزبون في «الطلبيات» لا فاتورةً --}}

            <button
                type="button"
                wire:click="saveAsQuote"
                wire:confirm="حفظ الأصناف كعرض سعر؟ تُحفظ طلبيةً للزبون في «الطلبيات»، ولا تتحرك البضاعة ولا رصيد الزبون حتى تُرسل فاتورةً. خصم الفاتورة والتوصيل لا يُحفظان في الطلبية."
                wire:loading.attr="disabled"
                @disabled(empty($cart) || $invoiceLocked || $isReturnMode)
                title="حفظ الفاتورة كعرض سعر: طلبية للزبون لا فاتورة"
                class="rounded-xl border border-sky-200 bg-sky-50 px-1.5 py-2.5 text-xs font-black text-sky-700 transition hover:bg-white disabled:opacity-40"
            >
                <span class="block"><flux:icon.document-text class="inline size-4 align-text-bottom" aria-hidden="true" /> عرض سعر</span>
                <span class="mt-1 block text-xs font-bold text-sky-600">حفظ كطلبية</span>
            </button>



            {{-- واتساب --}}

            <button
                type="button"
                x-on:click="window.__posWhatsAppWindow = window.posSharesInvoiceFile?.() ? null : window.open('about:blank', '_blank')"
                wire:click="sendInvoiceWhatsApp"
                wire:loading.attr="disabled"
                title="حفظ الفاتورة أولاً ثم إرسال ملف PDF عبر واتساب"
                class="rounded-xl border border-green-200 bg-green-50 px-1.5 py-2.5 text-xs font-black text-green-700 transition hover:bg-green-100 disabled:opacity-50"
            >
                <span class="block"><flux:icon.chat-bubble-left-right class="inline size-4 align-text-bottom" aria-hidden="true" /> واتساب</span>
                <span class="mt-1 block text-xs font-bold text-green-600">حفظ وإرسال</span>
            </button>



        </div>
