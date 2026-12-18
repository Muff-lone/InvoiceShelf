import type { Customer } from './customer'
import type { Invoice } from './invoice'
import type { Company, CompanyBankAccount } from './company'
import type { Currency } from './currency'
import type { User } from './user'
import type { CustomFieldValue } from './custom-field'

export interface PaymentMethod {
  id: number
  name: string
  company_id: number
  type: string | null
  company?: Company
}

export interface Transaction {
  id: number
  transaction_id: string
  type: string
  status: string
  transaction_date: string
  invoice_id: number | null
  invoice?: Invoice
  company?: Company
}

export interface Payment {
  id: number
  payment_number: string
  payment_date: string
  notes: string | null
  amount: number
  unique_hash: string
  company_id: number
  payment_method_id: number | null
  creator_id: number
  customer_id: number
  exchange_rate: number
  base_amount: number
  currency_id: number
  company_bank_account_id?: number | null
  variable_symbol?: string | null
  constant_symbol?: string | null
  specific_symbol?: string | null
  bank_transaction_id?: number | null
  exchange_difference_minor?: number | null
  transaction_id: number | null
  sequence_number: number
  formatted_created_at: string
  formatted_payment_date: string
  payment_pdf_url: string
  customer?: Customer
  allocations?: PaymentAllocation[]
  allocated_amount?: number
  unallocated_amount?: number
  base_allocated_amount?: number
  base_unallocated_amount?: number
  payment_method?: PaymentMethod
  fields?: CustomFieldValue[]
  company?: Company
  currency?: Currency
  transaction?: Transaction
}

export interface PaymentAllocation {
  id?: number
  invoice_id: number
  amount: number
  base_amount?: number
  invoice?: Invoice
}

export interface CreatePaymentPayload {
  payment_date: string
  payment_number: string
  customer_id: number
  amount: number
  currency_id?: number | null
  company_bank_account_id?: number | null
  variable_symbol?: string | null
  constant_symbol?: string | null
  specific_symbol?: string | null
  allocations?: Array<Pick<PaymentAllocation, 'invoice_id' | 'amount'>>
  payment_method_id?: number | null
  notes?: string | null
  exchange_rate?: number
  customFields?: CustomFieldValue[]
  fields?: CustomFieldValue[]
}

export interface BankTransactionSuggestedInvoice {
  id: number
  invoice_number: string
  variable_symbol: string | null
  customer_id: number
  customer_name: string | null
  due_amount: number
  total: number
  currency_id: number
  formatted_due_date: string | null
  score: number
  reasons: string[]
}

export interface BankTransaction {
  id: number
  company_id: number
  company_bank_account_id: number | null
  external_id: string | null
  source: string
  booking_date: string | null
  direction: string
  amount: number
  currency_id: number
  currency_code: string | null
  variable_symbol: string | null
  constant_symbol: string | null
  specific_symbol: string | null
  counter_account: string | null
  counter_iban: string | null
  counter_name: string | null
  message: string | null
  match_status: 'pending' | 'matched' | 'ignored'
  payment_id: number | null
  matched_at: string | null
  currency?: Currency
  bank_account?: CompanyBankAccount
  payment?: {
    id: number
    payment_number: string
    allocations: Array<{
      invoice_id: number
      invoice_number?: string | null
      amount: number
    }>
  }
  suggested_invoices?: BankTransactionSuggestedInvoice[]
}
