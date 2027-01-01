<script setup lang="ts">
import { reactive, ref, computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { required, minLength, email, helpers } from '@vuelidate/validators'
import { useVuelidate } from '@vuelidate/core'
import CustomFieldInput from '@/scripts/features/shared/custom-fields/CustomFieldInput.vue'
import { useCustomFields } from '@/scripts/features/shared/custom-fields/use-custom-fields'
import type { CustomFieldValue } from '@/scripts/types/domain/custom-field'
import type {
  BankAccountQrMode,
  CompanyBankAccount,
  CompanyVatRegime,
} from '@/scripts/types/domain/company'
import { sortCurrenciesCzechFirst } from '@/scripts/utils/currencies'
import { useGlobalStore } from '../../../../stores/global.store'
import { useCompanyStore } from '../../../../stores/company.store'

interface CompanyFormData {
  name: string | null
  email: string | null
  website: string | null
  logo: string | null
  ico: string | null
  tax_id: string | null
  vat_id: string | null
  vat_payer: boolean
  vat_regime: CompanyVatRegime
  registry_info: string | null
  address: {
    address_street_1: string
    address_street_2: string
    country_id: number | null
    state: string
    city: string
    phone: string
    zip: string
  }
}

interface BankAccountFormRow {
  localKey: string
  id: number | null
  label: string
  currency_id: number | null
  bank_name: string
  account_holder: string
  account_prefix: string
  account_number: string
  bank_code: string
  iban: string
  bic: string
  qr_mode: BankAccountQrMode
  is_default: boolean
  has_fio_token: boolean
  fio_api_token: string
  clear_fio_token: boolean
}

interface FilePreview {
  image: string
}

const companyStore = useCompanyStore()
const globalStore = useGlobalStore()
const { t } = useI18n()

const isSaving = ref<boolean>(false)

function resolveInitialVatRegime(): CompanyVatRegime {
  const existing = companyStore.selectedCompany?.vat_regime
  if (existing) return existing
  return companyStore.selectedCompany?.vat_payer === false ? 'non_vat_payer' : 'vat_payer'
}

const companyForm = reactive<CompanyFormData>({
  name: companyStore.selectedCompany?.name ?? null,
  email: companyStore.selectedCompany?.email ?? null,
  website: companyStore.selectedCompany?.website ?? null,
  logo: companyStore.selectedCompany?.logo ?? null,
  ico: companyStore.selectedCompany?.ico ?? companyStore.selectedCompany?.tax_id ?? null,
  tax_id: companyStore.selectedCompany?.tax_id ?? companyStore.selectedCompany?.ico ?? null,
  vat_id: companyStore.selectedCompany?.vat_id ?? null,
  vat_payer: companyStore.selectedCompany?.vat_payer ?? true,
  vat_regime: resolveInitialVatRegime(),
  registry_info: companyStore.selectedCompany?.registry_info ?? null,
  address: {
    address_street_1: (companyStore.selectedCompany?.address as Record<string, string>)?.address_street_1 ?? '',
    address_street_2: (companyStore.selectedCompany?.address as Record<string, string>)?.address_street_2 ?? '',
    country_id: (companyStore.selectedCompany?.address as Record<string, number | null>)?.country_id ?? null,
    state: (companyStore.selectedCompany?.address as Record<string, string>)?.state ?? '',
    city: (companyStore.selectedCompany?.address as Record<string, string>)?.city ?? '',
    phone: (companyStore.selectedCompany?.address as Record<string, string>)?.phone ?? '',
    zip: (companyStore.selectedCompany?.address as Record<string, string>)?.zip ?? '',
  },
})

let nextAccountKey = 1
function makeAccountRow(overrides: Partial<BankAccountFormRow> = {}): BankAccountFormRow {
  return {
    localKey: `bank-account-${nextAccountKey++}`,
    id: null,
    label: '',
    currency_id: null,
    bank_name: '',
    account_holder: '',
    account_prefix: '',
    account_number: '',
    bank_code: '',
    iban: '',
    bic: '',
    qr_mode: 'auto',
    is_default: false,
    has_fio_token: false,
    fio_api_token: '',
    clear_fio_token: false,
    ...overrides,
  }
}

function currencyIdByCode(code: string): number | null {
  return globalStore.currencies.find((c) => c.code === code)?.id ?? null
}

function buildInitialBankAccounts(source?: CompanyBankAccount[]): BankAccountFormRow[] {
  const czkId = currencyIdByCode('CZK') ?? companyStore.selectedCompanyCurrency?.id ?? null
  const eurId = currencyIdByCode('EUR')

  if (source?.length) {
    const mapped = source.map((acc) =>
      makeAccountRow({
        id: acc.id ?? null,
        label: acc.label ?? '',
        currency_id: acc.currency_id ?? null,
        bank_name: acc.bank_name ?? '',
        account_holder: acc.account_holder ?? '',
        account_prefix: acc.account_prefix ?? '',
        account_number: acc.account_number ?? '',
        bank_code: acc.bank_code ?? '',
        iban: acc.iban ?? '',
        bic: acc.bic ?? '',
        qr_mode: acc.qr_mode ?? 'auto',
        is_default: Boolean(acc.is_default),
        has_fio_token: Boolean(acc.has_fio_token),
      }),
    )

    if (mapped.length === 1) {
      const firstCurrency = mapped[0].currency_id
      const secondCurrency = firstCurrency === eurId ? czkId : eurId
      mapped.push(
        makeAccountRow({
          label: secondCurrency === eurId ? 'EUR účet' : 'CZK účet',
          currency_id: secondCurrency,
          is_default: true,
        }),
      )
    }

    return mapped
  }

  const company = companyStore.selectedCompany
  return [
    makeAccountRow({
      label: 'Hlavní účet (CZK)',
      currency_id: czkId,
      bank_name: company?.bank_name ?? '',
      account_holder: company?.bank_account_holder ?? '',
      account_prefix: company?.bank_account_prefix ?? '',
      account_number: company?.bank_account_number ?? '',
      bank_code: company?.bank_code ?? '',
      iban: company?.bank_iban ?? '',
      bic: company?.bank_bic ?? '',
      is_default: true,
    }),
    makeAccountRow({
      label: 'EUR účet',
      currency_id: eurId,
      is_default: true,
    }),
  ]
}

const bankAccounts = ref<BankAccountFormRow[]>(
  buildInitialBankAccounts(companyStore.selectedCompany?.bank_accounts),
)

watch(
  () => globalStore.currencies,
  (currencies) => {
    if (!currencies.length) return
    const czkId = currencyIdByCode('CZK') ?? companyStore.selectedCompanyCurrency?.id ?? null
    const eurId = currencyIdByCode('EUR')
    bankAccounts.value.forEach((row, idx) => {
      if (row.currency_id === null && !row.id) {
        row.currency_id = idx === 0 ? czkId : eurId
      }
    })
  },
)

watch(
  () => companyForm.vat_regime,
  (regime) => {
    companyForm.vat_payer = regime === 'vat_payer'
  },
)

const currencyOptions = computed(() =>
  sortCurrenciesCzechFirst(globalStore.currencies).map((c) => ({
    id: c.id,
    label: `${c.code} — ${c.name}`,
  })),
)

const vatRegimeOptions = computed(() => [
  { value: 'vat_payer', label: t('settings.company_info.vat_regimes.vat_payer') },
  { value: 'non_vat_payer', label: t('settings.company_info.vat_regimes.non_vat_payer') },
  { value: 'identified_person', label: t('settings.company_info.vat_regimes.identified_person') },
])

const qrModeOptions = computed(() => [
  { value: 'auto', label: t('settings.company_info.qr_modes.auto') },
  { value: 'spayd', label: t('settings.company_info.qr_modes.spayd') },
  { value: 'epc', label: t('settings.company_info.qr_modes.epc') },
  { value: 'none', label: t('settings.company_info.qr_modes.none') },
])

function addBankAccount(): void {
  bankAccounts.value.push(
    makeAccountRow({
      label: `Účet č. ${bankAccounts.value.length + 1}`,
      currency_id: currencyIdByCode('EUR') ?? currencyIdByCode('CZK'),
    }),
  )
}

function removeBankAccount(index: number): void {
  if (bankAccounts.value.length <= 1) return
  bankAccounts.value.splice(index, 1)
}

const customFieldScope = 'companyCustomFields'

const customFieldHolder = reactive({
  company: {
    customFields: [] as CustomFieldValue[],
    fields: (companyStore.selectedCompany?.fields ?? []) as CustomFieldValue[],
  },
})

const customFields = useCustomFields({
  store: customFieldHolder,
  storeProp: 'company',
  type: 'Company',
  // A company always exists, so its answers are always being edited.
  isEdit: () => true,
})

const previewLogo = ref<FilePreview[]>([])
const logoFileBlob = ref<string | null>(null)
const logoFileName = ref<string | null>(null)
const isCompanyLogoRemoved = ref<boolean>(false)

if (companyForm.logo) {
  previewLogo.value.push({ image: companyForm.logo })
}

const rules = computed(() => ({
  name: {
    required: helpers.withMessage(t('validation.required'), required),
    minLength: helpers.withMessage(t('validation.name_min_length'), minLength(3)),
  },
  email: {
    email: helpers.withMessage(t('validation.email_incorrect'), email),
  },
  address: {
    country_id: {
      required: helpers.withMessage(t('validation.required'), required),
    },
  },
}))

const v$ = useVuelidate(
  rules,
  computed(() => companyForm)
)

globalStore.fetchCountries()
globalStore.fetchCurrencies()

function onFileInputChange(
  _fileName: string,
  file: string,
  _fileCount: number,
  fileList: { name: string }
): void {
  logoFileName.value = fileList.name
  logoFileBlob.value = file
}

function onFileInputRemove(): void {
  logoFileBlob.value = null
  isCompanyLogoRemoved.value = true
}

async function updateCompanyData(): Promise<void> {
  v$.value.$touch()
  if (v$.value.$invalid) return

  isSaving.value = true

  const filledBankAccounts: CompanyBankAccount[] = bankAccounts.value
    .filter((row) =>
      row.id !== null ||
      Boolean(
        row.account_number.trim() ||
        row.iban.trim() ||
        row.bank_name.trim() ||
        row.bank_code.trim() ||
        row.bic.trim(),
      ),
    )
    .map((row, idx) => ({
      ...(row.id ? { id: row.id } : {}),
      label: row.label.trim() || `Účet č. ${idx + 1}`,
      currency_id: row.currency_id,
      bank_name: row.bank_name.trim() || null,
      account_holder: row.account_holder.trim() || null,
      account_prefix: row.account_prefix.trim() || null,
      account_number: row.account_number.trim() || null,
      bank_code: row.bank_code.trim() || null,
      iban: row.iban.trim() || null,
      bic: row.bic.trim() || null,
      qr_mode: row.qr_mode,
      is_default: row.is_default,
      is_active: true,
      sort_order: idx,
      ...(row.fio_api_token.trim() ? { fio_api_token: row.fio_api_token.trim() } : {}),
      ...(row.clear_fio_token ? { clear_fio_token: true } : {}),
    }))

  const primaryAccount = filledBankAccounts.find((a) => a.is_default) ?? filledBankAccounts[0]

  try {
    const res = await companyStore.updateCompany({
      name: companyForm.name ?? '',
      email: companyForm.email,
      website: companyForm.website,
      ico: companyForm.ico,
      tax_id: companyForm.ico,
      vat_id: companyForm.vat_id,
      vat_payer: companyForm.vat_regime === 'vat_payer',
      vat_regime: companyForm.vat_regime,
      registry_info: companyForm.registry_info,
      bank_name: primaryAccount?.bank_name ?? null,
      bank_account_holder: primaryAccount?.account_holder ?? null,
      bank_iban: primaryAccount?.iban ?? null,
      bank_bic: primaryAccount?.bic ?? null,
      bank_account_prefix: primaryAccount?.account_prefix ?? null,
      bank_account_number: primaryAccount?.account_number ?? null,
      bank_code: primaryAccount?.bank_code ?? null,
      bank_accounts: filledBankAccounts,
      address: companyForm.address,
      customFields: customFieldHolder.company.customFields,
    })

    if (res.data) {
      bankAccounts.value = buildInitialBankAccounts(res.data.bank_accounts)

      if (logoFileBlob.value || isCompanyLogoRemoved.value) {
        const logoData = new FormData()

        if (logoFileBlob.value) {
          logoData.append(
            'company_logo',
            JSON.stringify({
              name: logoFileName.value,
              data: logoFileBlob.value,
            })
          )
        }
        logoData.append('is_company_logo_removed', String(isCompanyLogoRemoved.value))

        await companyStore.updateCompanyLogo(logoData)
        logoFileBlob.value = null
        isCompanyLogoRemoved.value = false
      }
    }
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <form @submit.prevent="updateCompanyData">
    <BaseSettingCard
      :title="$t('settings.company_info.company_info')"
      :description="$t('settings.company_info.section_description')"
    >
      <BaseInputGrid class="mt-5">
        <BaseInputGroup :label="$t('settings.company_info.company_logo')">
          <BaseFileUploader
            v-model="previewLogo"
            base64
            @change="onFileInputChange"
            @remove="onFileInputRemove"
          />
        </BaseInputGroup>
      </BaseInputGrid>

      <BaseInputGrid class="mt-5">
        <BaseInputGroup
          :label="$t('settings.company_info.company_name')"
          :error="v$.name.$error && v$.name.$errors[0]?.$message"
          required
        >
          <BaseInput
            v-model="companyForm.name"
            :invalid="v$.name.$error"
            @blur="v$.name.$touch()"
          />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('settings.company_info.phone')">
          <BaseInput v-model="companyForm.address.phone" type="tel" />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('settings.company_info.email')"
          :error="v$.email.$error && v$.email.$errors[0]?.$message"
        >
          <BaseInput
            v-model="companyForm.email"
            type="email"
            :invalid="v$.email.$error"
            @blur="v$.email.$touch()"
          />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('settings.company_info.website')">
          <BaseInput
            v-model="companyForm.website"
            type="text"
            placeholder="www.example.cz"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('settings.company_info.country')"
          :error="
            v$.address.country_id.$error &&
            v$.address.country_id.$errors[0]?.$message
          "
          required
        >
          <BaseMultiselect
            v-model="companyForm.address.country_id"
            label="name"
            :invalid="v$.address.country_id.$error"
            :options="globalStore.countries"
            value-prop="id"
            :can-deselect="true"
            :can-clear="false"
            searchable
            track-by="name"
          />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('settings.company_info.state')">
          <BaseInput v-model="companyForm.address.state" name="state" type="text" />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('settings.company_info.city')">
          <BaseInput v-model="companyForm.address.city" type="text" />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('settings.company_info.zip')">
          <BaseInput v-model="companyForm.address.zip" />
        </BaseInputGroup>

        <div>
          <BaseInputGroup :label="$t('settings.company_info.address')">
            <BaseTextarea v-model="companyForm.address.address_street_1" rows="2" />
          </BaseInputGroup>
          <BaseTextarea
            v-model="companyForm.address.address_street_2"
            :aria-label="$t('general.street_2')"
            rows="2"
            class="mt-2"
          />
        </div>

        <div class="space-y-6">
          <BaseInputGroup :label="$t('settings.company_info.ico')">
            <BaseInput v-model="companyForm.ico" type="text" />
          </BaseInputGroup>
          <BaseInputGroup :label="$t('settings.company_info.vat_id')">
            <BaseInput v-model="companyForm.vat_id" type="text" />
          </BaseInputGroup>
          <BaseInputGroup :label="$t('settings.company_info.vat_regime')">
            <BaseMultiselect
              v-model="companyForm.vat_regime"
              :options="vatRegimeOptions"
              value-prop="value"
              label="label"
              track-by="label"
              :can-deselect="false"
              :can-clear="false"
            />
          </BaseInputGroup>
          <BaseInputGroup :label="$t('settings.company_info.registry_info')">
            <BaseTextarea v-model="companyForm.registry_info" rows="2" />
          </BaseInputGroup>
        </div>

        <CustomFieldInput
          v-for="field in customFields"
          :key="field.id"
          :custom-field-scope="customFieldScope"
          :field="field"
        />
      </BaseInputGrid>

      <BaseDivider class="mt-8 mb-6" />

      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h3 class="text-lg font-medium text-heading">
            {{ $t('settings.company_info.bank_accounts') }}
          </h3>
          <p class="mt-1 text-sm text-muted">
            {{ $t('settings.company_info.bank_accounts_description') }}
          </p>
        </div>
        <BaseButton
          type="button"
          size="sm"
          variant="primary-outline"
          @click="addBankAccount"
        >
          <template #left="slotProps">
            <BaseIcon name="PlusIcon" :class="slotProps.class" />
          </template>
          {{ $t('settings.company_info.add_bank_account') }}
        </BaseButton>
      </div>

      <div class="space-y-4">
        <div
          v-for="(account, index) in bankAccounts"
          :key="account.localKey"
          class="p-4 rounded-xl border border-line-default bg-surface-secondary space-y-4"
        >
          <div class="flex items-center justify-between gap-3 pb-3 border-b border-line-light">
            <h4 class="font-medium text-heading">
              {{ $t('settings.company_info.bank_account_card_title', { number: index + 1 }) }}
            </h4>
            <BaseButton
              v-if="bankAccounts.length > 1"
              type="button"
              size="xs"
              variant="gray"
              @click="removeBankAccount(index)"
            >
              {{ $t('settings.company_info.remove_bank_account') }}
            </BaseButton>
          </div>

          <BaseInputGrid>
            <BaseInputGroup :label="$t('settings.company_info.bank_account_label')">
              <BaseInput
                v-model="account.label"
                :placeholder="$t('settings.company_info.bank_account_label_placeholder')"
                type="text"
              />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.bank_account_currency')">
              <BaseMultiselect
                v-model="account.currency_id"
                :options="currencyOptions"
                value-prop="id"
                label="label"
                track-by="label"
                searchable
                :can-deselect="false"
              />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.bank_name')">
              <BaseInput v-model="account.bank_name" type="text" />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.bank_account_holder')">
              <BaseInput v-model="account.account_holder" type="text" />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.bank_account_prefix')">
              <BaseInput v-model="account.account_prefix" type="text" />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.bank_account_number')">
              <BaseInput v-model="account.account_number" type="text" />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.bank_code')">
              <BaseInput v-model="account.bank_code" type="text" />
            </BaseInputGroup>

            <BaseInputGroup
              :label="$t('settings.company_info.bank_iban')"
              :help-text="$t('settings.company_info.bank_iban_help')"
            >
              <BaseInput v-model="account.iban" type="text" />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.bank_bic')">
              <BaseInput v-model="account.bic" type="text" />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.qr_mode')">
              <BaseMultiselect
                v-model="account.qr_mode"
                :options="qrModeOptions"
                value-prop="value"
                label="label"
                track-by="label"
                :can-deselect="false"
                :can-clear="false"
              />
            </BaseInputGroup>

            <BaseInputGroup
              :label="$t('settings.company_info.fio_api_token')"
              :help-text="account.has_fio_token ? $t('settings.company_info.fio_token_configured') : undefined"
            >
              <BaseInput
                v-model="account.fio_api_token"
                type="password"
                revealable
                autocomplete="off"
              />
              <BaseCheckbox
                v-if="account.has_fio_token"
                v-model="account.clear_fio_token"
                :label="$t('settings.company_info.clear_fio_token')"
                class="mt-2"
              />
            </BaseInputGroup>

            <BaseInputGroup :label="$t('settings.company_info.bank_is_default')">
              <BaseSwitch v-model="account.is_default" class="mt-1 flex" />
            </BaseInputGroup>
          </BaseInputGrid>
        </div>
      </div>

      <BaseButton
        :loading="isSaving"
        :disabled="isSaving"
        type="submit"
        class="mt-6"
      >
        <template #left="slotProps">
          <BaseIcon
            v-if="!isSaving"
            :class="slotProps.class"
            name="ArrowDownOnSquareIcon"
          />
        </template>
        {{ $t('settings.company_info.save') }}
      </BaseButton>

    </BaseSettingCard>
  </form>
</template>
