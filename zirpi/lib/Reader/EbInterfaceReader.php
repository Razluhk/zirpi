<?php

/**
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Zirpi\Reader;

use OCA\Zirpi\Model\InvoiceModel;
use OCA\Zirpi\Model\Node;
use OCA\Zirpi\Service\Detector;

/**
 * Reads an Austrian ebInterface invoice (the XML standard of AUSTRIAPRO,
 * accepted by e-rechnung.gv.at for invoices to the federal government),
 * versions 4.0 to 6.1, into the EN 16931 model, so that the page, the key
 * facts, the GiroCode, the field numbers and printing work as for the other
 * formats.
 *
 * The versions share most of their elements. Where one was renamed or moved,
 * the lookups below name the newest first and say which versions the others
 * belong to. Up to 4.3 the attributes are in the namespace of the invoice,
 * from 5.0 on in none (attribute()).
 *
 * ebInterface has no official binding to EN 16931 (version 7.0 is to
 * bring one). The assignment here follows the meaning of the elements as the
 * schema and its documentation describe them and states only what the
 * invoice states, apart from the totals without VAT and of VAT, which are
 * added up from the VAT items. Fields without an EN 16931 term go into a
 * group of national details ("NAT"), shown under their ebInterface names.
 *
 * Up to 4.3 an invoice gives a VAT rate or the text of an exemption, but no
 * VAT category. A rate above zero can only be the standard rate category of
 * EN 16931 (S); for the rest the category stays open.
 */
final class EbInterfaceReader {
    use XmlHelpers;

    /** XPath prefix of the invoice's elements (see XmlHelpers). */
    private const PREFIX = 'e';

    /** DocumentType => UNTDID 1001 (BT-3). */
    private const DOCUMENT_TYPES = [
        'Invoice' => '380', 'FinalSettlement' => '380', 'InvoiceForPartialDelivery' => '326',
        'InvoiceForAdvancePayment' => '386', 'CreditMemo' => '381', 'SubsequentCredit' => '381',
        'SubsequentDebit' => '383', 'SelfBilling' => '389',
    ];

    /** TaxCategoryCode (UNCL 5305) => VAT category of EN 16931; AA (lower rate) is a standard rate there. */
    private const CATEGORIES = ['AA' => 'S', 'S' => 'S', 'Z' => 'Z', 'E' => 'E', 'AE' => 'AE', 'K' => 'K', 'G' => 'G', 'O' => 'O', 'L' => 'L', 'M' => 'M'];

    /** The namespace of the invoice, which names its version: .../schema/6p1/ */
    private string $namespace = '';

    public function read(\DOMDocument $doc, string $format = Detector::EBINTERFACE): InvoiceModel {
        $root = $doc->documentElement;
        $this->xpath = new \DOMXPath($doc);
        $this->namespace = (string)$root?->namespaceURI;
        $this->xpath->registerNamespace(self::PREFIX, $this->namespace);
        // NoPayment: the document says that nothing is to be paid.
        $noPayment = $this->paymentKind($this->first('PaymentMethod', $root)) === 'NoPayment';
        return new InvoiceModel(Detector::EBINTERFACE, new Node('invoice', 'invoice', null, [], $this->invoice($root)), noPayment: $noPayment);
    }

    /** An attribute, in no namespace (from 5.0 on) or in that of the invoice (up to 4.3). */
    private function attribute(?\DOMElement $element, string $name): ?string {
        $value = trim((string)$element?->getAttribute($name));
        if ($value === '') {
            $value = trim((string)$element?->getAttributeNS($this->namespace, $name));
        }
        return $value === '' ? null : $value;
    }

    /** "6.1" from http://www.ebinterface.at/schema/6p1/ */
    private function version(): string {
        return str_replace('p', '.', basename($this->namespace));
    }

    /** @return list<\DOMElement> the VAT items: TaxItem, up to 4.3 VATItem, in 4.0 Item */
    private function vatItems(?\DOMElement $root): array {
        return [...$this->all('Tax/TaxItem', $root), ...$this->all('Tax/VAT/VATItem', $root), ...$this->all('Tax/VAT/Item', $root)];
    }

    /**
     * The VAT category and rate an element (a VAT item, a line, an allowance)
     * states in itself or in its TaxItem.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function rate(\DOMElement $element): array {
        $percent = $this->first('TaxItem/TaxPercent', $element) ?? $this->first('TaxPercent', $element);
        if ($percent !== null) {
            return [self::CATEGORIES[(string)$this->attribute($percent, 'TaxCategoryCode')] ?? null, trim($percent->textContent)];
        }
        // VATRate up to 4.3, TaxRate in 4.0.
        $rate = $this->text('VATRate', $element) ?? $this->text('TaxRate', $element);
        return [(float)$rate > 0 ? 'S' : null, $rate];
    }

    /** @return list<Node> */
    private function invoice(?\DOMElement $root): array {
        $type = $this->attribute($root, 'DocumentType');
        $out = [];
        $this->leaf($out, 'BT-1', $this->text('InvoiceNumber', $root));
        $this->leaf($out, 'BT-2', $this->date('InvoiceDate', $root));
        $this->leaf($out, 'BT-3', $type === null ? null : (self::DOCUMENT_TYPES[$type] ?? '380'));
        $this->leaf($out, 'BT-5', $this->attribute($root, 'InvoiceCurrency'));
        $this->leaf($out, 'BT-9', $this->date('PaymentConditions/DueDate', $root));
        $this->leaf($out, 'BT-13', $this->text('InvoiceRecipient/OrderReference/OrderID', $root));
        $this->leaf($out, 'BT-14', $this->text('Biller/OrderReference/OrderID', $root));
        $this->leaf($out, 'BT-16', $this->text('Delivery/DeliveryID', $root));
        $this->leaf($out, 'BT-19', $this->text('InvoiceRecipient/AccountingArea', $root));
        $this->leaf($out, 'BT-20', $this->terms($root));

        $this->note($out, $this->attribute($root, 'DocumentTitle'));
        // The groups of lines (ItemList) become one list; their texts stay as notes.
        foreach (['Details/HeaderDescription', 'Details/ItemList/HeaderDescription', 'Details/ItemList/FooterDescription', 'Comment', 'Details/FooterDescription'] as $path) {
            foreach ($this->all($path, $root) as $note) {
                $this->note($out, trim($note->textContent));
            }
        }
        foreach ($this->all('AdditionalInformation', $root) as $info) {
            $this->note($out, $this->join([$this->attribute($info, 'Key'), trim($info->textContent)], ': '));
        }
        $out[] = new Node('BG-2', 'PROCESS_CONTROL', null, [], [
            new Node('BT-24', 'Specification_identifier', 'ebInterface ' . $this->version()),
        ]);
        foreach ([...$this->all('CancelledOriginalDocument', $root), ...$this->all('RelatedDocument', $root)] as $related) {
            $children = [];
            $this->leaf($children, 'BT-25', $this->text('InvoiceNumber', $related));
            $this->leaf($children, 'BT-26', $this->date('InvoiceDate', $related));
            $this->group($out, 'BG-3', $children);
        }
        // In 4.0 the cancelled invoice is an attribute.
        $cancelled = $this->attribute($root, 'CancelledOriginalDocument');
        if ($cancelled !== null) {
            $this->group($out, 'BG-3', [new Node('BT-25', 'BT-25', $cancelled)]);
        }

        $this->group($out, 'BG-4', $this->party($this->first('Biller', $root), 'seller'));
        // An account owner other than the biller (an assignee, a factor) is
        // the payee, when every account names that same owner; with several
        // owners the payment code takes the holder of the account it uses.
        $owners = array_values(array_unique(array_map(
            fn (\DOMElement $account): string => (string)$this->text('BankAccountOwner', $account),
            $this->accounts($this->first('PaymentMethod', $root)),
        )));
        if (count($owners) === 1 && $owners[0] !== '' && $owners[0] !== $this->text('Biller/Address/Name', $root)) {
            $this->group($out, 'BG-10', [new Node('BT-59', 'BT-59', $owners[0])]);
        }
        $this->group($out, 'BG-7', $this->party($this->first('InvoiceRecipient', $root), 'buyer'));
        $period = [];
        $this->leaf($period, 'BT-73', $this->date('Delivery/Period/FromDate', $root));
        $this->leaf($period, 'BT-74', $this->date('Delivery/Period/ToDate', $root));
        $this->group($out, 'BG-14', $period);
        $this->group($out, 'BG-13', $this->delivery($this->first('Delivery', $root)));
        $this->group($out, 'BG-16', $this->payment($this->first('PaymentMethod', $root)));
        foreach (['Reduction' => 'BG-20', 'Surcharge' => 'BG-21', 'OtherVATableTax' => 'BG-21'] as $element => $id) {
            foreach ($this->all('ReductionAndSurchargeDetails/' . $element, $root) as $adjustment) {
                $this->group($out, $id, $this->adjustment($adjustment, $id === 'BG-20'));
            }
        }
        $this->group($out, 'BG-22', $this->totals($root));
        foreach ($this->vatItems($root) as $item) {
            $this->group($out, 'BG-23', $this->vat($item));
        }
        $position = 0;
        foreach ($this->all('Details/ItemList/ListLineItem', $root) as $line) {
            $position++;
            $this->group($out, 'BG-25', $this->line($line, $position));
        }
        $this->group($out, 'NAT', $this->national($root, $type));
        return $out;
    }

    /** @return list<Node> seller (BG-4) or buyer (BG-7) */
    private function party(?\DOMElement $party, string $role): array {
        if ($party === null) {
            return [];
        }
        $seller = $role === 'seller';
        $address = $this->first('Address', $party);
        $out = [];
        $this->leaf($out, $seller ? 'BT-27' : 'BT-44', $this->text('Name', $address));
        // The number the other side knows this party by.
        $known = $this->text($seller ? 'InvoiceRecipientsBillerID' : 'BillersInvoiceRecipientID', $party);
        if ($known !== null) {
            $out[] = new Node($seller ? 'BT-29' : 'BT-46', 'identifier', $known);
        }
        foreach ($this->all('Address/AddressIdentifier', $party) as $id) {
            $scheme = ['GLN' => '0088', 'DUNS' => '0060'][(string)$this->attribute($id, 'AddressIdentifierType')] ?? null;
            $out[] = new Node($seller ? 'BT-29' : 'BT-46', 'identifier', trim($id->textContent), $scheme === null ? [] : ['scheme_identifier' => $scheme]);
        }
        foreach ($this->all('FurtherIdentification', $party) as $id) {
            $kind = $this->attribute($id, 'IdentificationType');
            // The company register number (Firmenbuchnummer) is the legal registration.
            if ($seller && ($kind === 'FN' || $kind === 'FBNR')) {
                $this->leaf($out, 'BT-30', 'FN ' . preg_replace('~^FN\s*~', '', trim($id->textContent)));
                continue;
            }
            $out[] = new Node($seller ? 'BT-29' : 'BT-46', 'identifier', $this->join([$kind, trim($id->textContent)], ' '));
        }
        $vat = $this->text('VATIdentificationNumber', $party);
        // "00000000" is the placeholder for a party without a VAT number.
        $this->leaf($out, $seller ? 'BT-31' : 'BT-48', $vat === null || trim($vat, '0') === '' ? null : $vat);
        $this->group($out, $seller ? 'BG-5' : 'BG-8', $this->address($address, $seller ? 'seller' : 'buyer'));
        $contact = [];
        // Up to 4.3 the contact is one text in the address.
        $person = $this->join([$this->text('Contact/Salutation', $party), $this->text('Contact/Name', $party)], ' ') ?? $this->text('Address/Contact', $party);
        $this->leaf($contact, $seller ? 'BT-41' : 'BT-56', $person);
        $this->leaf($contact, $seller ? 'BT-42' : 'BT-57', $this->text('Contact/Phone', $party) ?? $this->text('Address/Phone', $party));
        $this->leaf($contact, $seller ? 'BT-43' : 'BT-58', $this->text('Contact/Email', $party) ?? $this->text('Address/Email', $party));
        $this->group($out, $seller ? 'BG-6' : 'BG-9', $contact);
        return $out;
    }

    /** @return list<Node> */
    private function address(?\DOMElement $place, string $role): array {
        if ($place === null) {
            return [];
        }
        $ids = [
            'seller' => ['BT-35', 'BT-36', 'BT-37', 'BT-38', 'BT-40'],
            'buyer' => ['BT-50', 'BT-51', 'BT-52', 'BT-53', 'BT-55'],
            'delivery' => ['BT-75', 'BT-76', 'BT-77', 'BT-78', 'BT-80'],
        ][$role];
        $out = [];
        $this->leaf($out, $ids[0], $this->text('Street', $place));
        // AddressExtension up to 5.0.
        $more = array_map(static fn (\DOMElement $e): string => trim($e->textContent), [...$this->all('AdditionalInformation', $place), ...$this->all('AddressExtension', $place)]);
        $this->leaf($out, $ids[1], $this->join([$this->text('POBox', $place) === null ? null : 'Postfach ' . $this->text('POBox', $place), ...$more], ', '));
        $this->leaf($out, $ids[2], $this->text('Town', $place));
        $this->leaf($out, $ids[3], $this->text('ZIP', $place));
        $country = $this->first('Country', $place);
        $this->leaf($out, $ids[4], $country === null ? null : ($this->attribute($country, 'CountryCode') ?? trim($country->textContent)));
        return $out;
    }

    /** @return list<Node> */
    private function delivery(?\DOMElement $delivery): array {
        if ($delivery === null) {
            return [];
        }
        $out = [];
        $this->leaf($out, 'BT-70', $this->text('Address/Name', $delivery));
        foreach ($this->all('Address/AddressIdentifier', $delivery) as $id) {
            $scheme = ['GLN' => '0088', 'DUNS' => '0060'][(string)$this->attribute($id, 'AddressIdentifierType')] ?? null;
            $out[] = new Node('BT-71', 'identifier', trim($id->textContent), $scheme === null ? [] : ['scheme_identifier' => $scheme]);
        }
        $this->leaf($out, 'BT-72', $this->date('Date', $delivery));
        $this->group($out, 'BG-15', $this->address($this->first('Address', $delivery), 'delivery'));
        return $out;
    }

    /**
     * The payment method under its element name. In 4.0 it is the type of the
     * element instead: xsi:type="eb:UniversalBankTransactionType".
     */
    private function paymentKind(?\DOMElement $method): ?string {
        foreach (['UniversalBankTransaction', 'SEPADirectDebit', 'DirectDebit', 'PaymentCard', 'NoPayment', 'OtherPayment'] as $kind) {
            if ($this->first($kind, $method) !== null) {
                return $kind;
            }
        }
        $type = (string)$method?->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'type');
        return preg_match('~^(?:[^:]+:)?(\w+)Type$~', trim($type), $match) === 1 ? $match[1] : null;
    }

    /** @return list<\DOMElement> the accounts to pay to; in 4.0 directly in the payment method */
    private function accounts(?\DOMElement $method): array {
        return [...$this->all('UniversalBankTransaction/BeneficiaryAccount', $method), ...$this->all('BeneficiaryAccount', $method)];
    }

    /** @return list<Node> */
    private function payment(?\DOMElement $method): array {
        if ($method === null) {
            return [];
        }
        $out = [];
        $kind = $this->paymentKind($method);
        $this->leaf($out, 'BT-81', match ($kind) {
            'UniversalBankTransaction' => '58',
            'SEPADirectDebit' => '59',
            'DirectDebit' => '49',
            'PaymentCard' => '48',
            default => null,
        });
        // NoPayment (nothing is to be paid) and OtherPayment have no UNTDID
        // counterpart; they are named as the schema names them.
        $this->leaf($out, 'BT-82', $this->join([
            in_array($kind, ['NoPayment', 'OtherPayment'], true) ? $kind : null,
            $this->text('Comment', $method),
        ], ', '));
        $this->leaf($out, 'BT-83', $this->text('UniversalBankTransaction/PaymentReference', $method) ?? $this->text('PaymentReference', $method));
        foreach ($this->accounts($method) as $account) {
            $children = [];
            $this->leaf($children, 'BT-84', $this->text('IBAN', $account) ?? $this->text('BankAccountNr', $account));
            $this->leaf($children, 'BT-85', $this->text('BankAccountOwner', $account));
            $this->leaf($children, 'BT-86', $this->text('BIC', $account));
            $this->group($out, 'BG-17', $children);
        }
        $debit = $this->first('SEPADirectDebit', $method);
        $mandate = [];
        $this->leaf($mandate, 'BT-89', $this->text('MandateReference', $debit));
        $this->leaf($mandate, 'BT-90', $this->text('CreditorID', $debit));
        $this->leaf($mandate, 'BT-91', $this->text('IBAN', $debit));
        $this->group($out, 'BG-19', $mandate);
        return $out;
    }

    /** Payment terms (BT-20): the discounts and the comment. */
    private function terms(?\DOMElement $root): ?string {
        $parts = [];
        foreach ($this->all('PaymentConditions/Discount', $root) as $discount) {
            $parts[] = $this->join(['Skonto', $this->text('Percentage', $discount) === null ? null : $this->text('Percentage', $discount) . ' %',
                $this->text('Amount', $discount), $this->text('PaymentDate', $discount) === null ? null : 'bis ' . $this->text('PaymentDate', $discount)], ' ');
        }
        $parts[] = $this->text('PaymentConditions/Comment', $root);
        return $this->join($parts, '; ');
    }

    /** @return list<Node> a document level allowance (BG-20) or charge (BG-21) */
    private function adjustment(\DOMElement $adjustment, bool $allowance): array {
        $ids = $allowance ? ['BT-92', 'BT-93', 'BT-94', 'BT-95', 'BT-96', 'BT-97'] : ['BT-99', 'BT-100', 'BT-101', 'BT-102', 'BT-103', 'BT-104'];
        $out = [];
        $this->leaf($out, $ids[0], $this->text('Amount', $adjustment) ?? $this->text('TaxAmount', $adjustment));
        $this->leaf($out, $ids[1], $this->text('BaseAmount', $adjustment) ?? $this->text('TaxableAmount', $adjustment));
        $this->leaf($out, $ids[2], $this->text('Percentage', $adjustment));
        [$category, $rate] = $this->rate($adjustment);
        $this->leaf($out, $ids[3], $category);
        $this->leaf($out, $ids[4], $rate);
        $this->leaf($out, $ids[5], $this->join([$this->text('TaxID', $adjustment), $this->text('Comment', $adjustment)], ' '));
        return $out;
    }

    /** @return list<Node> */
    private function totals(?\DOMElement $root): array {
        $net = [];
        $vat = [];
        foreach ($this->vatItems($root) as $item) {
            [$taxable, $tax] = $this->vatAmounts($item);
            $net[] = (string)$taxable;
            $vat[] = (string)$tax;
        }
        $out = [];
        $this->leaf($out, 'BT-109', DecimalAmount::sum($net));
        $this->leaf($out, 'BT-110', DecimalAmount::sum($vat));
        $this->leaf($out, 'BT-112', $this->text('TotalGrossAmount', $root));
        $this->leaf($out, 'BT-113', $this->text('PrepaidAmount', $root));
        $this->leaf($out, 'BT-114', $this->text('RoundingAmount', $root));
        // 4.0 knows no other amount to pay than the total.
        $this->leaf($out, 'BT-115', $this->text($this->version() === '4.0' ? 'TotalGrossAmount' : 'PayableAmount', $root));
        return $out;
    }

    /** @return array{0: ?string, 1: ?string} taxable amount and VAT; TaxedAmount and Amount up to 4.3 */
    private function vatAmounts(\DOMElement $item): array {
        return [
            $this->text('TaxableAmount', $item) ?? $this->text('TaxedAmount', $item),
            $this->text('TaxAmount', $item) ?? $this->text('Amount', $item),
        ];
    }

    /** @return list<Node> one VAT item */
    private function vat(\DOMElement $item): array {
        [$taxable, $tax] = $this->vatAmounts($item);
        [$category, $rate] = $this->rate($item);
        $out = [];
        $this->leaf($out, 'BT-116', $taxable);
        $this->leaf($out, 'BT-117', $tax ?? '0');
        $this->leaf($out, 'BT-118', $category);
        $this->leaf($out, 'BT-119', $rate);
        $this->leaf($out, 'BT-120', $this->text('Comment', $item) ?? $this->text('TaxExemption', $item));
        $this->leaf($out, 'BT-121', $this->attribute($this->first('TaxExemption', $item), 'TaxExemptionCode'));
        return $out;
    }

    /** @return list<Node> one invoice line (ListLineItem) */
    private function line(\DOMElement $line, int $position): array {
        $out = [];
        $this->leaf($out, 'BT-126', $this->text('PositionNumber', $line) ?? (string)$position);
        $quantity = $this->first('Quantity', $line);
        $this->leaf($out, 'BT-129', $quantity === null ? null : trim($quantity->textContent));
        $this->leaf($out, 'BT-130', $this->attribute($quantity, 'Unit'));
        $this->leaf($out, 'BT-131', $this->text('LineItemAmount', $line));
        $this->leaf($out, 'BT-132', $this->text('InvoiceRecipientsOrderReference/OrderPositionNumber', $line));
        foreach (['ReductionListLineItem' => true, 'SurchargeListLineItem' => false, 'OtherVATableTaxListLineItem' => false] as $element => $allowance) {
            foreach ($this->all('ReductionAndSurchargeListLineItemDetails/' . $element, $line) as $adjustment) {
                $children = [];
                $this->leaf($children, $allowance ? 'BT-136' : 'BT-141', $this->text('Amount', $adjustment) ?? $this->text('TaxAmount', $adjustment));
                $this->leaf($children, $allowance ? 'BT-137' : 'BT-142', $this->text('BaseAmount', $adjustment) ?? $this->text('TaxableAmount', $adjustment));
                $this->leaf($children, $allowance ? 'BT-138' : 'BT-143', $this->text('Percentage', $adjustment));
                $this->leaf($children, $allowance ? 'BT-139' : 'BT-144', $this->join([$this->text('TaxID', $adjustment), $this->text('Comment', $adjustment)], ' '));
                $this->group($out, $allowance ? 'BG-27' : 'BG-28', $children);
            }
        }
        $price = [];
        $unitPrice = $this->first('UnitPrice', $line);
        $this->leaf($price, 'BT-146', $unitPrice === null ? null : trim($unitPrice->textContent));
        $this->leaf($price, 'BT-149', $this->attribute($unitPrice, 'BaseQuantity'));
        $this->group($out, 'BG-29', $price);
        [$category, $rate] = $this->rate($line);
        $vat = [];
        $this->leaf($vat, 'BT-151', $category);
        $this->leaf($vat, 'BT-152', $rate);
        $this->group($out, 'BG-30', $vat);

        $item = [];
        $this->leaf($item, 'BT-153', $this->join(array_map(static fn (\DOMElement $d): string => trim($d->textContent), $this->all('Description', $line)), ' '));
        foreach ($this->all('ArticleNumber', $line) as $number) {
            $value = trim($number->textContent);
            match ($this->attribute($number, 'ArticleNumberType')) {
                'BillersArticleNumber' => $item[] = new Node('BT-155', 'Item_Sellers_identifier', $value),
                'InvoiceRecipientsArticleNumber' => $item[] = new Node('BT-156', 'Item_Buyers_identifier', $value),
                'GTIN' => $item[] = new Node('BT-157', 'Item_standard_identifier', $value, ['scheme_identifier' => '0160']),
                default => $item[] = new Node('BT-158', 'Item_classification_identifier', $value, ['scheme_identifier' => $this->attribute($number, 'ArticleNumberType') ?? 'PZN']),
            };
        }
        foreach ($this->all('AdditionalInformation', $line) as $info) {
            // Up to 4.3 the details are elements of their own (SerialNumber, Weight ...).
            $details = $this->all('*', $info);
            foreach ($details === [] ? [$info] : $details as $detail) {
                $item[] = new Node('BG-32', 'ITEM_ATTRIBUTES', null, [], [
                    new Node('BT-160', 'Item_attribute_name', $this->attribute($detail, 'Key') ?? $this->join([$detail->localName, $this->attribute($detail, 'ClassificationSchema')], ' ')),
                    new Node('BT-161', 'Item_attribute_value', $this->join([trim($detail->textContent), $this->attribute($detail, 'Unit')], ' ')),
                ]);
            }
        }
        // Up to 4.3; EN 16931 has a reason for the exemption only in the VAT breakdown.
        $exemption = $this->text('TaxExemption', $line);
        if ($exemption !== null) {
            $item[] = new Node('BG-32', 'ITEM_ATTRIBUTES', null, [], [
                new Node('BT-160', 'Item_attribute_name', 'TaxExemption'),
                new Node('BT-161', 'Item_attribute_value', $exemption),
            ]);
        }
        $this->group($out, 'BG-31', $item);
        return $out;
    }

    /**
     * The ebInterface fields without an EN 16931 term, under their element name.
     *
     * @return list<Node>
     */
    private function national(?\DOMElement $root, ?string $type): array {
        $rows = [
            ['DocumentType', $type],
            ['Language', $this->attribute($root, 'Language')],
            ['SubOrganizationID', $this->text('InvoiceRecipient/SubOrganizationID', $root)],
            ['OrderingParty', $this->join([$this->text('OrderingParty/Address/Name', $root), $this->text('OrderingParty/VATIdentificationNumber', $root)], ', ')],
            ['MinimumPayment', $this->text('PaymentConditions/MinimumPayment', $root)],
        ];
        foreach ($this->all('Tax/OtherTax', $root) as $tax) {
            $rows[] = ['OtherTax', $this->join([$this->text('Comment', $tax), $this->text('TaxAmount', $tax) ?? $this->text('Amount', $tax)], ' ')];
        }
        foreach ($this->all('Details/BelowTheLineItem', $root) as $item) {
            $rows[] = ['BelowTheLineItem', $this->join([$this->text('Description', $item), $this->text('LineItemAmount', $item), $this->text('Reason', $item)], ' ')];
        }
        // An account number from before the IBAN is of no use without its bank.
        foreach ($this->accounts($this->first('PaymentMethod', $root)) as $account) {
            if ($this->text('IBAN', $account) === null) {
                $rows[] = ['BankCode', $this->join([$this->text('BankCode', $account), $this->text('BankName', $account)], ' ')];
            }
        }
        $exchange = $this->first('CurrencyExchangeInformation', $root);
        if ($exchange !== null) {
            $rows[] = ['CurrencyExchangeInformation', $this->join([$this->text('Currency', $exchange), $this->text('ExchangeRate', $exchange), $this->text('ExchangeRateDate', $exchange)], ' ')];
        }
        $out = [];
        foreach ($rows as [$name, $value]) {
            if ($value !== null && $value !== '') {
                $out[] = new Node('NAT-ROW', $name, $value);
            }
        }
        return $out;
    }
}
