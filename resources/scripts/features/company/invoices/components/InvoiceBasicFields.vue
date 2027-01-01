<template>
  <div class="grid grid-cols-12 gap-4 mt-5 mb-6 md:gap-8 md:mb-8">
    <BaseCustomerSelectPopup
      :valid="v.customer_id"
      :content-loading="isLoading"
      type="invoice"
      class="col-span-12 lg:col-span-6 pe-0"
    />

    <RecurringFields
      v-if="isRecurring"
      :is-loading="isLoading"
      :is-edit="isEdit"
      :custom-fields="customFields"
      :custom-field-scope="customFieldScope"
    />

    <BaseInputGrid
      v-else
      class="col-span-12 p-4 border lg:col-span-6 glass rounded-xl md:p-5"
    >
      <BaseInputGroup
        :label="$t('invoices.invoice_date')"
        :content-loading="isLoading"
        required
        :error="v.invoice_date.$error && v.invoice_date.$errors[0].$message"
      >
        <BaseDatePicker
          v-model="invoiceStore.newInvoice.invoice_date"
          :content-loading="isLoading"
          :calendar-button="true"
          calendar-button-icon="calendar"
          :enable-time="enableTime"
          :time24hr="time24h"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.due_date')"
        :content-loading="isLoading"
      >
        <BaseDatePicker
          v-model="invoiceStore.newInvoice.due_date"
          :content-loading="isLoading"
          :calendar-button="true"
          calendar-button-icon="calendar"
        />
      </BaseInputGroup>

      <BaseInputGroup
        v-if="showTaxableSupplyDate"
        :label="$t('invoices.taxable_supply_date')"
        :content-loading="isLoading"
      >
        <BaseDatePicker
          v-model="invoiceStore.newInvoice.taxable_supply_date"
          :content-loading="isLoading"
          :calendar-button="true"
          calendar-button-icon="calendar"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.invoice_number')"
        :content-loading="isLoading"
        :error="v.invoice_number.$error && v.invoice_number.$errors[0].$message"
        required
      >
        <BaseInput
          v-model="invoiceStore.newInvoice.invoice_number"
          :content-loading="isLoading"
          @input="v.invoice_number.$touch()"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.ref_number')"
        :content-loading="isLoading"
        :error="v.reference_number?.$error && v.reference_number.$errors[0]?.$message"
      >
        <BaseInput
          v-model="invoiceStore.newInvoice.reference_number"
          :content-loading="isLoading"
          type="text"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.payment_method')"
        :content-loading="isLoading"
      >
        <BaseMultiselect
          v-model="invoiceStore.newInvoice.payment_method"
          :options="paymentMethodOptions"
          value-prop="value"
          label="label"
          track-by="label"
          :content-loading="isLoading"
          :can-deselect="false"
          :can-clear="false"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.variable_symbol')"
        :content-loading="isLoading"
      >
        <BaseInput
          v-model="invoiceStore.newInvoice.variable_symbol"
          :content-loading="isLoading"
          type="text"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.constant_symbol')"
        :content-loading="isLoading"
      >
        <BaseInput
          v-model="invoiceStore.newInvoice.constant_symbol"
          :content-loading="isLoading"
          placeholder="0308"
          type="text"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.specific_symbol')"
        :content-loading="isLoading"
      >
        <BaseInput
          v-model="invoiceStore.newInvoice.specific_symbol"
          :content-loading="isLoading"
          type="text"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.currency')"
        :content-loading="isLoading"
      >
        <BaseMultiselect
          v-model="invoiceStore.newInvoice.currency_id"
          :options="currencyOptions"
          value-prop="id"
          label="label"
          track-by="label"
          searchable
          :content-loading="isLoading"
          :can-deselect="false"
          :can-clear="false"
          :placeholder="$t('invoices.select_currency')"
          @update:model-value="onCurrencyChange"
        />
      </BaseInputGroup>

      <BaseInputGroup
        v-if="bankAccountOptions.length"
        :label="$t('invoices.bank_account')"
        :content-loading="isLoading"
        :help-text="bankAccountMismatchHint"
      >
        <BaseMultiselect
          v-model="invoiceStore.newInvoice.company_bank_account_id"
          :options="bankAccountOptions"
          value-prop="value"
          label="label"
          track-by="label"
          :content-loading="isLoading"
          :can-deselect="false"
          :can-clear="false"
          :placeholder="$t('invoices.select_bank_account')"
        />
      </BaseInputGroup>

      <BaseInputGroup
        :label="$t('invoices.vat_regime')"
        :content-loading="isLoading"
      >
        <BaseMultiselect
          v-model="invoiceStore.newInvoice.vat_regime"
          :options="vatRegimeOptions"
          value-prop="value"
          label="label"
          track-by="label"
          :content-loading="isLoading"
          :can-deselect="false"
          :can-clear="false"
        />
      </BaseInputGroup>

      <BaseInputGroup
        v-if="showVatClause"
        :label="$t('invoices.vat_clause_text')"
        :content-loading="isLoading"
      >
        <BaseInput
          v-model="invoiceStore.newInvoice.vat_clause_text"
          :content-loading="isLoading"
          type="text"
        />
      </BaseInputGroup>

      <ExchangeRateConverter
        :store="invoiceStore"
        store-prop="newInvoice"
        :v="v"
        :is-loading="isLoading"
        :is-edit="isEdit"
        :customer-currency="invoiceStore.newInvoice.currency_id"
      />

      <!-- Document-level custom fields sit with the number and the dates:
           they are attributes of the document, not a separate section. -->
      <CustomFieldInput
        v-for="field in customFields"
        :key="field.id"
        :custom-field-scope="customFieldScope"
        :field="field"
      />
    </BaseInputGrid>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ExchangeRateConverter } from '../../../shared/document-form'
import { useInvoiceStore } from '../store'
import { useCompanyStore } from '@/scripts/stores/company.store'
import { useGlobalStore } from '@/scripts/stores/global.store'
import { sortCurrenciesCzechFirst } from '@/scripts/utils/currencies'
import RecurringFields from './RecurringFields.vue'
import CustomFieldInput from '@/scripts/features/shared/custom-fields/CustomFieldInput.vue'
import { useCustomFields } from '@/scripts/features/shared/custom-fields/use-custom-fields'

interface ValidationField {
  $error: boolean
  $errors: Array<{ $message: string }>
  $touch: () => void
}

interface Props {
  v: Record<string, ValidationField>
  isLoading?: boolean
  isEdit?: boolean
  isRecurring?: boolean
  companySettings?: Record<string, string>
}

const props = withDefaults(defineProps<Props>(), {
  isLoading: false,
  isEdit: false,
  isRecurring: false,
  companySettings: () => ({}),
})

const invoiceStore = useInvoiceStore()
const companyStore = useCompanyStore()
const globalStore = useGlobalStore()
const { t } = useI18n()
const customFieldScope = 'newInvoice'

onMounted(() => {
  void globalStore.fetchCurrencies()
})

const currencyOptions = computed(() =>
  sortCurrenciesCzechFirst(globalStore.currencies).map((c) => ({
    id: c.id,
    label: `${c.code} — ${c.name}`,
  })),
)

const activeBankAccounts = computed(() =>
  (companyStore.selectedCompany?.bank_accounts ?? []).filter(
    (account) => account.is_active !== false && account.id,
  ),
)

const bankAccountOptions = computed(() =>
  activeBankAccounts.value.map((account) => {
    const numberPart = account.formatted_national_account || account.iban
    const parts = [
      account.label,
      account.currency_code ? `(${account.currency_code})` : '',
      numberPart ? `· ${numberPart}` : '',
    ].filter(Boolean)

    return {
      value: account.id as number,
      label: parts.join(' '),
    }
  }),
)

const bankAccountMismatchHint = computed<string | undefined>(() => {
  const selectedId = invoiceStore.newInvoice.company_bank_account_id
  const invoiceCurrencyId = invoiceStore.newInvoice.currency_id
  if (!selectedId || !invoiceCurrencyId) return undefined

  const account = activeBankAccounts.value.find((a) => a.id === selectedId)
  if (account?.currency_id && account.currency_id !== invoiceCurrencyId) {
    return t('invoices.bank_account_currency_mismatch')
  }

  return undefined
})

const vatRegimeOptions = computed(() => [
  { value: 'standard_vat', label: t('invoices.vat_regimes.standard_vat') },
  { value: 'non_vat_payer', label: t('invoices.vat_regimes.non_vat_payer') },
  {
    value: 'identified_person_domestic',
    label: t('invoices.vat_regimes.identified_person_domestic'),
  },
  { value: 'eu_b2b_reverse_charge', label: t('invoices.vat_regimes.eu_b2b_reverse_charge') },
  { value: 'domestic_reverse_charge', label: t('invoices.vat_regimes.domestic_reverse_charge') },
  { value: 'exempt', label: t('invoices.vat_regimes.exempt') },
  {
    value: 'third_country_outside_scope',
    label: t('invoices.vat_regimes.third_country_outside_scope'),
  },
])

const showTaxableSupplyDate = computed<boolean>(() => {
  const regime = invoiceStore.newInvoice.vat_regime
  return !regime || (regime !== 'non_vat_payer' && regime !== 'identified_person_domestic')
})

watch(
  () => invoiceStore.newInvoice.vat_regime,
  (regime) => {
    if (regime === 'non_vat_payer' || regime === 'identified_person_domestic') {
      invoiceStore.newInvoice.taxable_supply_date = ''
    } else if (!invoiceStore.newInvoice.taxable_supply_date && invoiceStore.newInvoice.invoice_date) {
      invoiceStore.newInvoice.taxable_supply_date = String(invoiceStore.newInvoice.invoice_date).slice(0, 10)
    }
  },
)

const showVatClause = computed<boolean>(() => {
  const regime = invoiceStore.newInvoice.vat_regime
  return Boolean(
    (regime && regime !== 'standard_vat') || invoiceStore.newInvoice.vat_clause_text,
  )
})

function onCurrencyChange(value: unknown): void {
  const currencyId = value ? Number(value) : null
  if (!currencyId) return

  const currency = globalStore.currencies.find((c) => c.id === currencyId)
  if (currency) {
    invoiceStore.newInvoice.selectedCurrency = currency
  }
  invoiceStore.selectBankAccountForCurrency(currencyId)
}

const paymentMethodOptions = computed(() => [
  { value: 'bank_transfer', label: t('invoices.payment_methods.bank_transfer') },
  { value: 'cash', label: t('invoices.payment_methods.cash') },
  { value: 'card', label: t('invoices.payment_methods.card') },
  { value: 'cod', label: t('invoices.payment_methods.cod') },
])

const customFields = useCustomFields({
  store: invoiceStore,
  storeProp: 'newInvoice',
  type: 'Invoice',
  isEdit: () => props.isEdit === true,
})


const enableTime = computed<boolean>(() => {
  return (
    props.companySettings?.invoice_use_time
    ?? companyStore.selectedCompanySettings?.invoice_use_time
  ) === 'YES'
})

const time24h = computed<boolean>(() => {
  const format =
    props.companySettings?.carbon_time_format
    ?? companyStore.selectedCompanySettings?.carbon_time_format
    ?? ''
  return format.indexOf('H') > -1
})
</script>
