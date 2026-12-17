<?php

namespace App\Enums;

enum DocumentType: string
{
    case Order = 'ORD';
    case Quotation = 'QT';
    case Csn = 'CSN';
    case Do = 'DO';
    case JobSheet = 'JS';
    case Invoice = 'INV';
    case Receipt = 'OR';
    case Proforma = 'PI';
    case BreakBulk = 'BB';
    case Subsheet = 'SS';
    case CommissionBatch = 'CB';
    case CommissionSlip = 'CS';
    case CommissionPo = 'CPO';
    case CommissionPi = 'CPI';
    case CashBill = 'CBL';
    // a COD invoice has its own running number (user, 11 Nov 2026)
    case CodInvoice = 'CIV';
    case RefundNote = 'RN';
    case PaymentVoucher = 'PV';
    // goods given back to the customer, and the credit note issued from it (client, 6 Dec 2026)
    case GoodsReturn = 'GRS';
    case CreditNote = 'CN';
    // a Cash order's total went up after its Cash Bill's 3 days (client, 17 Dec 2026)
    case DebitNote = 'DN';
    /** the Quotations page (Q-KL-261000001) */
    case Quote = 'Q';
}
