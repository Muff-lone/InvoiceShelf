import type { Customer } from './customer'
import type { User } from './user'
import type { Company } from './company'
import type { Currency } from './currency'
import type { Tax } from './tax'
import type { CustomFieldValue } from './custom-field'

export interface InvoicePaymentAllocation {
  id: number
  payment_id: number
  amount: number
  base_amount?: number
  payment?: {
    id: number
    payment_number: string
    formatted_payment_date?: string
  }
}

export enum InvoiceStatus {
  DRAFT = 'DRAFT',
  SENT = 'SENT',
  VIEWED = 'VIEWED',
  COMPLETED = 'COMPLETED',
}

export enum InvoicePaidStatus {
  UNPAID = 'UNPAID',
  PARTIALLY_PAID = 'PARTIALLY_PAID',
  PAID = 'PAID',
}

export type DiscountType = 'fixed' | 'percentage'

export type InvoiceType = 'INVOICE' | 'CREDIT_NOTE'

export type InvoiceVatRegime =
  | 'standard_vat'
  | 'non_vat_payer'
  | 'identified_person_domestic'
  | 'eu_b2b_reverse_charge'
  | 'domestic_reverse_charge'
  | 'exempt'
  | 'third_country_outside_scope'

export interface CreditNoteRef {
  id: number
  invoice_number: string
}

/**
 * How much of an invoice has been reversed by credit notes: nothing, some of
 * it, or all of it. Emitted by the API alongside `credited_total`.
 */
export type CreditedStatus = 'NONE' | 'PARTIAL' | 'FULL'

export interface RelatedInvoice {
  id: number
  invoice_number: string
  invoice_date: string
  formatted_invoice_date: string
  total: number
  unique_hash: string
}

export interface InvoiceItem {
  id: number | string
  name: string
  description: string | null
  discount_type: DiscountType
  price: number
  quantity: number
  unit_name: string | null
  discount: number
  discount_val: number
  tax: number
  total: number
  invoice_id: number | null
  item_id: number | null
  company_id: number
  base_price: number
  exchange_rate: number
  base_discount_val: number
  base_tax: number
  base_total: number
  recurring_invoice_id: number | null
  taxes?: Tax[]
  fields?: CustomFieldValue[]
}

export interface Invoice {
  id: number
  invoice_date: string
  due_date: string
  taxable_supply_date?: string | null
  invoice_number: string
  reference_number: string | null
  variable_symbol?: string | null
  constant_symbol?: string | null
  specific_symbol?: string | null
  payment_method?: string | null
  type: InvoiceType
  related_invoice_id: number | null
  related_invoice?: RelatedInvoice | null
  credit_notes?: CreditNoteRef[]
  credit_reason?: string | null
  /** Amount already credited off this invoice, as a positive number of cents. */
  credited_total?: number
  credited_status?: CreditedStatus
  /** Credited quantity per original invoice item, keyed by invoice_items.id. */
  credited_quantities?: Record<string, number>
  status: InvoiceStatus
  paid_status: InvoicePaidStatus
  tax_per_item: string | null
  tax_included: boolean | null
  discount_per_item: string | null
  notes: string | null
  intro_text?: string | null
  discount_type: DiscountType
  discount: number
  discount_val: number
  sub_total: number
  total: number
  tax: number
  due_amount: number
  sent: boolean | null
  viewed: boolean | null
  unique_hash: string
  template_name: string | null
  customer_id: number
  recurring_invoice_id: number | null
  sequence_number: number
  exchange_rate: number
  base_discount_val: number
  base_sub_total: number
  base_total: number
  creator_id: number
  base_tax: number
  base_due_amount: number
  currency_id: number
  company_bank_account_id?: number | null
  bank_account_snapshot?: Record<string, unknown> | null
  vat_regime?: InvoiceVatRegime | null
  vat_clause_text?: string | null
  formatted_created_at: string
  invoice_pdf_url: string
  formatted_invoice_date: string
  formatted_due_date: string
  formatted_taxable_supply_date?: string | null
  formatted_payment_method?: string | null
  allow_edit: boolean
  payment_module_enabled: boolean
  sales_tax_type: string | null
  sales_tax_address_type: string | null
  overdue: boolean | null
  payment_allocations?: InvoicePaymentAllocation[]
  items?: InvoiceItem[]
  customer?: Customer
  creator?: User
  taxes?: Tax[]
  fields?: CustomFieldValue[]
  company?: Company
  currency?: Currency
}

export interface CreateInvoicePayload {
  invoice_date: string
  due_date: string
  taxable_supply_date?: string | null
  invoice_number: string
  reference_number?: string | null
  variable_symbol?: string | null
  constant_symbol?: string | null
  specific_symbol?: string | null
  payment_method?: string | null
  customer_id: number
  currency_id?: number | null
  exchange_rate?: number | null
  company_bank_account_id?: number | null
  vat_regime?: InvoiceVatRegime | null
  vat_clause_text?: string | null
  template_name?: string | null
  notes?: string | null
  intro_text?: string | null
  discount_type?: DiscountType
  discount?: number
  discount_val?: number
  tax_per_item?: string | null
  tax_included?: boolean | null
  discount_per_item?: string | null
  sales_tax_type?: string | null
  sales_tax_address_type?: string | null
  items: CreateInvoiceItemPayload[]
  taxes?: Partial<Tax>[]
  customFields?: CustomFieldValue[]
  fields?: CustomFieldValue[]
}

export interface CreditNoteItemPayload {
  /** id of the ORIGINAL invoice item being credited. */
  id: number
  quantity: number
}

/**
 * Payload for POST /invoices/{id}/credit-note. An absent or empty `items` list
 * credits every remaining quantity, which is the full reversal.
 */
export interface CreateCreditNotePayload {
  items?: CreditNoteItemPayload[]
  reason?: string | null
}

export interface CreateInvoiceItemPayload {
  item_id?: number | null
  name: string
  description?: string | null
  quantity: number
  price: number
  discount_type?: DiscountType
  discount?: number
  discount_val?: number
  tax?: number
  total?: number
  taxes?: Partial<Tax>[]
  unit_name?: string | null
}
