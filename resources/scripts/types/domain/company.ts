import type { CustomFieldValue } from './custom-field'
import type { Address } from './user'
import type { Role } from './role'
import type { User } from './user'

export type CompanyVatRegime = 'vat_payer' | 'non_vat_payer' | 'identified_person'

export type BankAccountQrMode = 'auto' | 'spayd' | 'epc' | 'none'

export interface CompanyBankAccount {
  id?: number | null
  company_id?: number
  currency_id: number | null
  currency_code?: string | null
  label: string
  bank_name?: string | null
  account_holder?: string | null
  account_prefix?: string | null
  account_number?: string | null
  bank_code?: string | null
  formatted_national_account?: string | null
  iban?: string | null
  bic?: string | null
  qr_mode?: BankAccountQrMode
  is_default?: boolean
  is_active?: boolean
  sort_order?: number
  has_fio_token?: boolean
  fio_last_sync_at?: string | null
  fio_api_token?: string | null
  clear_fio_token?: boolean
}

export interface Company {
  id: number
  name: string
  email?: string | null
  website?: string | null
  ico?: string | null
  vat_id: string | null
  tax_id: string | null
  vat_payer?: boolean
  vat_regime?: CompanyVatRegime | null
  registry_info?: string | null
  bank_name?: string | null
  bank_account_holder?: string | null
  bank_iban?: string | null
  bank_bic?: string | null
  bank_account_prefix?: string | null
  bank_account_number?: string | null
  bank_code?: string | null
  bank_accounts?: CompanyBankAccount[]
  logo: string | null
  logo_path: string | null
  unique_hash: string
  owner_id: number
  slug: string
  created_at: string
  updated_at: string
  address?: Address
  owner?: User
  user_role?: string | null
  /** Answers to the company's own custom fields, when it has any. */
  fields?: CustomFieldValue[]
}

export interface CompanySetting {
  id: number
  company_id: number
  option: string
  value: string | null
}

export interface CompanyInvitation {
  id: number
  company_id: number
  email: string
  token: string
  status: CompanyInvitationStatus
  expires_at: string
  created_at: string
  company?: Company
  role?: Role
  invited_by?: User
}

export enum CompanyInvitationStatus {
  PENDING = 'pending',
  ACCEPTED = 'accepted',
  DECLINED = 'declined',
  EXPIRED = 'expired',
}
