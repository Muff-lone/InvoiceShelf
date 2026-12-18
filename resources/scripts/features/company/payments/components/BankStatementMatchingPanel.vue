<template>
  <div class="space-y-6">
    <BaseCard container-class="p-4 md:p-5">
      <div class="mb-4">
        <h2 class="text-lg font-medium text-heading">
          {{ $t('payments.import_statement_title') }}
        </h2>
        <p class="mt-1 text-sm text-muted">
          {{ $t('payments.import_statement_help') }}
        </p>
      </div>

      <div class="grid grid-cols-1 gap-4 md:grid-cols-12 md:items-end">
        <BaseInputGroup
          :label="$t('payments.select_bank_account')"
          class="md:col-span-4"
        >
          <BaseMultiselect
            v-model="selectedAccountId"
            :options="accountFilterOptions"
            value-prop="value"
            label="label"
            track-by="label"
            :can-deselect="false"
            :can-clear="false"
          />
        </BaseInputGroup>

        <div class="md:col-span-5">
          <label
            for="bank-statement-file-input"
            class="block text-sm font-medium text-heading mb-1.5"
          >
            {{ $t('payments.choose_statement_file') }}
          </label>
          <input
            id="bank-statement-file-input"
            ref="fileInputRef"
            type="file"
            accept=".csv,.gpc,.xml,.txt"
            class="block w-full text-sm text-body file:me-3 file:py-2 file:px-3 file:rounded-lg file:border file:border-line-default file:text-sm file:font-medium file:bg-surface-secondary file:text-heading hover:file:bg-hover cursor-pointer"
            @change="onFileSelected"
          />
        </div>

        <div class="flex flex-wrap gap-2 md:col-span-3 md:justify-end">
          <BaseButton
            type="button"
            variant="primary"
            :loading="isImporting"
            :disabled="isImporting || !selectedFile"
            @click="importStatement"
          >
            {{ $t('payments.import_statement') }}
          </BaseButton>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-3 pt-4 mt-4 border-t border-line-light">
        <BaseButton
          v-if="selectedAccountHasFio"
          type="button"
          variant="primary-outline"
          size="sm"
          :loading="isSyncingFio"
          :disabled="isSyncingFio"
          @click="syncFioBank"
        >
          {{ $t('payments.sync_fio') }}
        </BaseButton>

        <BaseButton
          type="button"
          variant="primary-outline"
          size="sm"
          :loading="isAutoMatching"
          :disabled="isAutoMatching"
          @click="runAutoMatch"
        >
          {{ $t('payments.run_auto_match') }}
        </BaseButton>
      </div>
    </BaseCard>

    <BaseCard container-class="p-4 md:p-5">
      <div class="flex flex-wrap items-center justify-between gap-3 pb-4 mb-4 border-b border-line-light">
        <div class="flex flex-wrap gap-2" role="tablist">
          <button
            v-for="tab in statusTabs"
            :key="tab.value"
            type="button"
            role="tab"
            :aria-selected="activeStatus === tab.value"
            :class="[
              'inline-flex items-center gap-2 px-3 py-1.5 text-sm font-medium rounded-lg border transition-colors',
              activeStatus === tab.value
                ? 'bg-primary-500 text-white border-primary-500'
                : 'bg-surface-secondary text-heading border-line-default hover:bg-hover',
            ]"
            @click="setStatusFilter(tab.value)"
          >
            <span>{{ tab.label }}</span>
            <span
              :class="[
                'px-1.5 py-0.5 text-xs rounded-full',
                activeStatus === tab.value ? 'bg-white/20 text-white' : 'bg-surface text-muted',
              ]"
            >
              {{ tab.count }}
            </span>
          </button>
        </div>

        <div class="w-full sm:w-64">
          <BaseInput
            v-model="searchQuery"
            :placeholder="$t('general.search')"
            :aria-label="$t('general.search')"
          >
            <template #left="slotProps">
              <BaseIcon name="MagnifyingGlassIcon" :class="slotProps.class" />
            </template>
          </BaseInput>
        </div>
      </div>

      <div v-if="isLoadingTransactions" class="py-8 text-center text-sm text-muted">
        <BaseSpinner class="w-6 h-6 mx-auto text-primary-500" />
      </div>

      <div
        v-else-if="!transactions.length"
        class="py-8 text-center text-sm text-muted rounded-lg bg-surface-secondary"
      >
        {{ $t('payments.no_bank_transactions') }}
      </div>

      <div v-else class="space-y-4">
        <div
          v-for="tx in transactions"
          :key="tx.id"
          class="p-4 rounded-xl border border-line-default bg-surface-secondary space-y-3"
        >
          <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-1 min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm font-semibold text-heading">
                  {{ tx.counter_name || tx.counter_account || tx.counter_iban || $t('payments.counterparty') }}
                </span>
                <span
                  v-if="tx.variable_symbol"
                  class="px-2 py-0.5 text-xs font-medium rounded-md bg-status-blue-bg text-status-blue"
                >
                  VS: {{ tx.variable_symbol }}
                </span>
                <span
                  v-if="tx.bank_account?.label"
                  class="px-2 py-0.5 text-xs rounded-md bg-surface text-muted border border-line-light"
                >
                  {{ tx.bank_account.label }}
                </span>
              </div>

              <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted">
                <span v-if="tx.booking_date">{{ tx.booking_date }}</span>
                <span v-if="tx.counter_account">{{ tx.counter_account }}</span>
                <span v-if="tx.message" class="text-body">{{ tx.message }}</span>
              </div>
            </div>

            <div class="text-end shrink-0">
              <div class="text-base font-semibold text-heading">
                <BaseFormatMoney :amount="tx.amount" :currency="tx.currency" />
              </div>
              <span
                v-if="tx.match_status === 'matched'"
                class="inline-block mt-1 px-2 py-0.5 text-xs font-medium rounded-md bg-status-green-bg text-status-green"
              >
                {{ $t('payments.match_status_matched') }}
              </span>
              <span
                v-else-if="tx.match_status === 'ignored'"
                class="inline-block mt-1 px-2 py-0.5 text-xs font-medium rounded-md bg-status-gray-bg text-status-gray"
              >
                {{ $t('payments.match_status_ignored') }}
              </span>
              <span
                v-else
                class="inline-block mt-1 px-2 py-0.5 text-xs font-medium rounded-md bg-status-yellow-bg text-status-yellow"
              >
                {{ $t('payments.match_status_pending') }}
              </span>
            </div>
          </div>

          <div
            v-if="tx.match_status === 'matched' && tx.payment"
            class="flex flex-wrap items-center gap-3 pt-3 border-t border-line-light text-sm"
          >
            <router-link
              :to="`/admin/payments/${tx.payment.id}/view`"
              class="font-medium text-primary-600 hover:text-primary-700"
            >
              {{ $t('payments.matched_payment', { number: tx.payment.payment_number }) }}
            </router-link>
            <template v-for="allocation in tx.payment.allocations" :key="allocation.invoice_id">
              <router-link
                v-if="allocation.invoice_number"
                :to="`/admin/invoices/${allocation.invoice_id}/view`"
                class="px-2 py-0.5 text-xs font-medium rounded-md bg-surface text-primary-600 border border-line-light hover:text-primary-700"
              >
                {{ allocation.invoice_number }}
              </router-link>
            </template>
          </div>

          <div
            v-else-if="tx.match_status === 'pending'"
            class="pt-3 border-t border-line-light space-y-3"
          >
            <div v-if="tx.suggested_invoices?.length" class="space-y-1.5">
              <p class="text-xs font-medium text-muted">
                {{ $t('payments.suggested_invoices') }}
              </p>
              <div class="flex flex-wrap gap-2">
                <BaseButton
                  v-for="suggestion in tx.suggested_invoices"
                  :key="suggestion.id"
                  type="button"
                  size="xs"
                  variant="primary-outline"
                  :disabled="busyTransactionId === tx.id"
                  @click="matchTransaction(tx.id, suggestion.id)"
                >
                  {{ $t('payments.pair_with_invoice', { number: suggestion.invoice_number }) }}
                  <span v-if="suggestion.customer_name" class="ms-1 text-muted">
                    ({{ suggestion.customer_name }})
                  </span>
                </BaseButton>
              </div>
            </div>

            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
              <div class="flex-1 min-w-0">
                <BaseMultiselect
                  v-model="manualInvoiceSelections[tx.id]"
                  :options="openInvoiceOptionsForCurrency(tx.currency_id)"
                  value-prop="id"
                  label="label"
                  track-by="label"
                  searchable
                  :placeholder="$t('payments.select_invoice_to_pair')"
                  :aria-label="$t('payments.select_invoice_to_pair')"
                />
              </div>

              <div class="flex flex-wrap gap-2 shrink-0">
                <BaseButton
                  type="button"
                  size="sm"
                  variant="primary"
                  :disabled="busyTransactionId === tx.id || !manualInvoiceSelections[tx.id]"
                  @click="matchTransaction(tx.id, manualInvoiceSelections[tx.id])"
                >
                  {{ $t('payments.pair_selected') }}
                </BaseButton>
                <BaseButton
                  type="button"
                  size="sm"
                  variant="gray"
                  :disabled="busyTransactionId === tx.id"
                  @click="toggleIgnore(tx.id)"
                >
                  {{ $t('payments.ignore_transaction') }}
                </BaseButton>
              </div>
            </div>
          </div>

          <div
            v-else-if="tx.match_status === 'ignored'"
            class="flex justify-end pt-3 border-t border-line-light"
          >
            <BaseButton
              type="button"
              size="xs"
              variant="primary-outline"
              :disabled="busyTransactionId === tx.id"
              @click="toggleIgnore(tx.id)"
            >
              {{ $t('payments.restore_transaction') }}
            </BaseButton>
          </div>
        </div>
      </div>
    </BaseCard>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { debouncedWatch } from '@vueuse/core'
import { paymentService } from '@/scripts/api/services/payment.service'
import { invoiceService } from '@/scripts/api/services/invoice.service'
import { useCompanyStore } from '@/scripts/stores/company.store'
import { useNotificationStore } from '@/scripts/stores/notification.store'
import { getErrorTranslationKey, handleApiError } from '@/scripts/utils/error-handling'
import type { BankTransaction } from '@/scripts/types/domain/payment'
import type { Invoice } from '@/scripts/types/domain/invoice'

const emit = defineEmits<{
  matched: []
}>()

const { t } = useI18n()
const companyStore = useCompanyStore()
const notificationStore = useNotificationStore()

const selectedAccountId = ref<number | string>('all')
const selectedFile = ref<File | null>(null)
const fileInputRef = ref<HTMLInputElement | null>(null)
const activeStatus = ref<'pending' | 'matched' | 'ignored'>('pending')
const searchQuery = ref('')

const isLoadingTransactions = ref(false)
const isImporting = ref(false)
const isSyncingFio = ref(false)
const isAutoMatching = ref(false)
const busyTransactionId = ref<number | null>(null)

const transactions = ref<BankTransaction[]>([])
const openInvoices = ref<Invoice[]>([])
const manualInvoiceSelections = reactive<Record<number, number | null>>({})
const statusCounts = reactive({
  pending: 0,
  matched: 0,
  ignored: 0,
})

const bankAccounts = computed(() =>
  (companyStore.selectedCompany?.bank_accounts ?? []).filter(
    (account) => account.is_active !== false && account.id,
  ),
)

const accountFilterOptions = computed(() => [
  { value: 'all', label: t('payments.all_bank_accounts') },
  ...bankAccounts.value.map((account) => ({
    value: account.id as number,
    label: account.currency_code ? `${account.label} (${account.currency_code})` : account.label,
  })),
])

const selectedAccount = computed(() =>
  selectedAccountId.value === 'all'
    ? null
    : bankAccounts.value.find((a) => a.id === Number(selectedAccountId.value)) ?? null,
)

const selectedAccountHasFio = computed(() => Boolean(selectedAccount.value?.has_fio_token))

const statusTabs = computed(() => [
  {
    value: 'pending' as const,
    label: t('payments.match_status_pending'),
    count: statusCounts.pending,
  },
  {
    value: 'matched' as const,
    label: t('payments.match_status_matched'),
    count: statusCounts.matched,
  },
  {
    value: 'ignored' as const,
    label: t('payments.match_status_ignored'),
    count: statusCounts.ignored,
  },
])

function openInvoiceOptionsForCurrency(currencyId: number): Array<{ id: number; label: string }> {
  return openInvoices.value
    .filter((inv) => !currencyId || inv.currency_id === currencyId)
    .map((inv) => ({
      id: inv.id,
      label: `${inv.invoice_number} — ${inv.customer?.name ?? ''} (VS ${inv.variable_symbol || '-'})`,
    }))
}

function onFileSelected(event: Event): void {
  const target = event.target as HTMLInputElement
  selectedFile.value = target.files?.[0] ?? null
}

function setStatusFilter(status: 'pending' | 'matched' | 'ignored'): void {
  activeStatus.value = status
  void fetchTransactions()
}

function showError(err: unknown): void {
  const normalized = handleApiError(err)
  const key = getErrorTranslationKey(normalized.message)
  notificationStore.showNotification({
    type: 'error',
    message: key ? t(key) : normalized.message,
  })
}

async function fetchTransactions(): Promise<void> {
  isLoadingTransactions.value = true
  try {
    const res = await paymentService.listBankTransactions({
      match_status: activeStatus.value,
      company_bank_account_id:
        selectedAccountId.value === 'all' ? undefined : Number(selectedAccountId.value),
      search: searchQuery.value.trim() || undefined,
      limit: 50,
    })
    transactions.value = res.data
    statusCounts.pending = res.meta?.counts?.pending ?? 0
    statusCounts.matched = res.meta?.counts?.matched ?? 0
    statusCounts.ignored = res.meta?.counts?.ignored ?? 0
  } catch (err) {
    showError(err)
  } finally {
    isLoadingTransactions.value = false
  }
}

async function fetchOpenInvoices(): Promise<void> {
  try {
    const res = await invoiceService.list({ status: 'DUE', limit: 100 })
    openInvoices.value = res.data.filter(
      (inv) => inv.type === 'INVOICE' && inv.status !== 'DRAFT' && inv.due_amount > 0,
    )
  } catch {
    openInvoices.value = []
  }
}

async function importStatement(): Promise<void> {
  if (!selectedFile.value) return
  isImporting.value = true
  try {
    const formData = new FormData()
    formData.append('file', selectedFile.value)
    if (selectedAccountId.value !== 'all') {
      formData.append('company_bank_account_id', String(selectedAccountId.value))
    }
    const res = await paymentService.importBankStatement(formData)
    notificationStore.showNotification({
      type: 'success',
      message: t('payments.import_summary', {
        imported: res.imported,
        matched: res.matched,
        skipped: res.skipped,
      }),
    })
    selectedFile.value = null
    if (fileInputRef.value) {
      fileInputRef.value.value = ''
    }
    await Promise.all([fetchTransactions(), fetchOpenInvoices()])
    if (res.matched > 0) {
      emit('matched')
    }
  } catch (err) {
    showError(err)
  } finally {
    isImporting.value = false
  }
}

async function syncFioBank(): Promise<void> {
  if (!selectedAccount.value?.id) return
  isSyncingFio.value = true
  try {
    const res = await paymentService.syncFioBankTransactions({
      company_bank_account_id: selectedAccount.value.id,
    })
    notificationStore.showNotification({
      type: 'success',
      message: t('payments.fio_sync_summary', {
        imported: res.imported,
        matched: res.matched,
      }),
    })
    await Promise.all([fetchTransactions(), fetchOpenInvoices()])
    if (res.matched > 0) {
      emit('matched')
    }
  } catch (err) {
    showError(err)
  } finally {
    isSyncingFio.value = false
  }
}

async function runAutoMatch(): Promise<void> {
  isAutoMatching.value = true
  try {
    const res = await paymentService.autoMatchBankTransactions()
    notificationStore.showNotification({
      type: 'success',
      message: t('payments.auto_match_summary', { matched: res.matched }),
    })
    await Promise.all([fetchTransactions(), fetchOpenInvoices()])
    if (res.matched > 0) {
      emit('matched')
    }
  } catch (err) {
    showError(err)
  } finally {
    isAutoMatching.value = false
  }
}

async function matchTransaction(transactionId: number, invoiceId: number | null | undefined): Promise<void> {
  if (!invoiceId) return
  busyTransactionId.value = transactionId
  try {
    await paymentService.matchBankTransaction(transactionId, {
      allocations: [{ invoice_id: invoiceId }],
    })
    notificationStore.showNotification({
      type: 'success',
      message: t('payments.paired_successfully'),
    })
    manualInvoiceSelections[transactionId] = null
    await Promise.all([fetchTransactions(), fetchOpenInvoices()])
    emit('matched')
  } catch (err) {
    showError(err)
  } finally {
    busyTransactionId.value = null
  }
}

async function toggleIgnore(transactionId: number): Promise<void> {
  busyTransactionId.value = transactionId
  try {
    await paymentService.ignoreBankTransaction(transactionId)
    await fetchTransactions()
  } catch (err) {
    showError(err)
  } finally {
    busyTransactionId.value = null
  }
}

debouncedWatch([searchQuery, selectedAccountId], () => {
  void fetchTransactions()
}, { debounce: 350 })

onMounted(() => {
  const defaultFio = bankAccounts.value.find((a) => a.has_fio_token)
  if (defaultFio?.id) {
    selectedAccountId.value = defaultFio.id
  }
  void Promise.all([fetchTransactions(), fetchOpenInvoices()])
})
</script>
