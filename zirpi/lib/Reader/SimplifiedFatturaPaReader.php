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
use OCA\Zirpi\Service\ReaderException;

/**
 * Reads an Italian simplified invoice (fattura semplificata, schema 1.0,
 * FSM10: small amounts, document types TD07 to TD09) into the EN 16931 model.
 *
 * It is a format of its own and gives less than the ordinary FatturaPA: the
 * amount of a line (Importo) includes VAT, next to it stands either the VAT
 * amount or the rate, and there is no VAT breakdown, no total and nothing
 * about payment. EN 16931 has no line amount with VAT, so it goes into a term
 * of its own (NAT-GROSS), which the page shows under its own heading. The
 * total is the sum of the lines, as the Sistema di Interscambio adds it up to
 * check the limit for these invoices. A net amount is not computed.
 */
final class SimplifiedFatturaPaReader {
    use XmlHelpers;
    use FatturaPaParts;

    /** XPath prefix of the invoice's elements (see XmlHelpers). */
    private const PREFIX = '';

    /** TipoDocumento => UNTDID 1001 (BT-3): simplified invoice, credit note, debit note. */
    private const DOCUMENT_TYPES = ['TD07' => '380', 'TD08' => '381', 'TD09' => '383'];

    /** @return list<InvoiceModel> one model per invoice body, in file order */
    public function readAll(\DOMDocument $doc): array {
        $this->xpath = new \DOMXPath($doc);
        $root = $doc->documentElement;
        $header = $this->first('FatturaElettronicaHeader', $root);
        $bodies = $this->all('FatturaElettronicaBody', $root);
        if (count($bodies) > self::MAX_BODIES) {
            throw new ReaderException(ReaderException::TOO_LARGE, 'FatturaPA with more invoices than the reader accepts');
        }
        // SoggettoEmittente CC: the buyer (cessionario / committente) issued it.
        $selfBilled = $this->text('SoggettoEmittente', $header) === 'CC';
        return array_map(fn (\DOMElement $body): InvoiceModel => new InvoiceModel(
            Detector::FATTURAPA,
            new Node('invoice', 'invoice', null, [], $this->invoice($header, $body, $selfBilled)),
            $selfBilled,
        ), $bodies);
    }

    /** @return list<Node> */
    private function invoice(?\DOMElement $header, \DOMElement $body, bool $selfBilled): array {
        $doc = $this->first('DatiGenerali/DatiGeneraliDocumento', $body);
        $corrected = $this->first('DatiGenerali/DatiFatturaRettificata', $body);
        $type = $this->text('TipoDocumento', $doc);
        $code = $type === null ? null : (self::DOCUMENT_TYPES[$type] ?? '380');
        $out = [];
        $this->leaf($out, 'BT-1', $this->text('Numero', $doc));
        $this->leaf($out, 'BT-2', $this->date('Data', $doc));
        $this->leaf($out, 'BT-3', $selfBilled && $code === '380' ? '389' : $code);
        $this->leaf($out, 'BT-5', $this->text('Divisa', $doc));
        $this->note($out, $this->text('ElementiRettificati', $corrected));
        $out[] = new Node('BG-2', 'PROCESS_CONTROL', null, [], [new Node('BT-24', 'Specification_identifier', 'FSM10')]);
        $preceding = [];
        $this->leaf($preceding, 'BT-25', $this->text('NumeroFR', $corrected));
        $this->leaf($preceding, 'BT-26', $this->date('DataFR', $corrected));
        $this->group($out, 'BG-3', $preceding);

        $seller = $this->first('CedentePrestatore', $header);
        $this->group($out, 'BG-4', $this->seller($seller));
        $this->group($out, 'BG-7', $this->buyer($this->first('CessionarioCommittente', $header)));
        $this->group($out, 'BG-11', $this->representative($this->first('RappresentanteFiscale', $seller)));
        $lines = $this->all('DatiBeniServizi', $body);
        $this->group($out, 'BG-22', $this->totals($lines));
        foreach ($this->all('Allegati', $body) as $attachment) {
            $this->group($out, 'BG-24', $this->attachment($attachment));
        }
        foreach ($lines as $i => $line) {
            $this->group($out, 'BG-25', $this->line($line, $i + 1));
        }
        $national = [];
        foreach ([
            'FormatoTrasmissione' => $this->text('DatiTrasmissione/FormatoTrasmissione', $header),
            'TipoDocumento' => $type,
            'RegimeFiscale' => $this->text('RegimeFiscale', $seller),
            'CodiceDestinatario' => $this->text('DatiTrasmissione/CodiceDestinatario', $header),
            'PECDestinatario' => $this->text('DatiTrasmissione/PECDestinatario', $header),
            'BolloVirtuale' => $this->text('BolloVirtuale', $doc),
        ] as $name => $value) {
            if ($value !== null) {
                $national[] = new Node('NAT-ROW', $name, $value);
            }
        }
        $this->group($out, 'NAT', $national);
        return $out;
    }

    /** @return list<Node> */
    private function seller(?\DOMElement $party): array {
        $out = [];
        $this->leaf($out, 'BT-27', $this->name($party));
        $register = $this->join([$this->text('IscrizioneREA/Ufficio', $party), $this->text('IscrizioneREA/NumeroREA', $party)], '-');
        if ($register !== null) {
            $out[] = new Node('BT-29', 'identifier', 'REA:' . $register);
        }
        $this->leaf($out, 'BT-30', $this->text('CodiceFiscale', $party));
        $this->leaf($out, 'BT-31', $this->vatNumber($party));
        $this->leaf($out, 'BT-33', $this->join([
            $this->text('IscrizioneREA/CapitaleSociale', $party),
            $this->text('IscrizioneREA/SocioUnico', $party),
            $this->text('IscrizioneREA/StatoLiquidazione', $party),
        ], ' '));
        $this->group($out, 'BG-5', $this->address($this->first('Sede', $party), 'seller'));
        return $out;
    }

    /** @return list<Node> the buyer, who may be named by a tax number alone */
    private function buyer(?\DOMElement $party): array {
        if ($party === null) {
            return [];
        }
        $out = [];
        $this->leaf($out, 'BT-44', $this->name($this->first('AltriDatiIdentificativi', $party)));
        $this->leaf($out, 'BT-47', $this->text('IdentificativiFiscali/CodiceFiscale', $party));
        $this->leaf($out, 'BT-48', $this->vatNumber($this->first('IdentificativiFiscali', $party)));
        $this->leaf($out, 'BT-49', $this->codiceDestinatario($party) ?? $this->text('../DatiTrasmissione/PECDestinatario', $party));
        $this->group($out, 'BG-8', $this->address($this->first('AltriDatiIdentificativi/Sede', $party), 'buyer'));
        return $out;
    }

    /** @return list<Node> */
    private function representative(?\DOMElement $party): array {
        $out = [];
        $this->leaf($out, 'BT-62', $this->name($party));
        $this->leaf($out, 'BT-63', $this->vatNumber($party));
        return $out;
    }

    /** Country and number of IdFiscaleIVA. */
    private function vatNumber(?\DOMElement $party): ?string {
        return $this->join([$this->text('IdFiscaleIVA/IdPaese', $party), $this->text('IdFiscaleIVA/IdCodice', $party)], '');
    }

    /**
     * @param list<\DOMElement> $lines
     * @return list<Node>
     */
    private function totals(array $lines): array {
        $vat = array_map(fn (\DOMElement $line): ?string => $this->text('DatiIVA/Imposta', $line), $lines);
        $out = [];
        // The VAT only when every line states it: a line may give its rate alone.
        $this->leaf($out, 'BT-110', in_array(null, $vat, true) ? null : DecimalAmount::sum($vat));
        $this->leaf($out, 'BT-112', DecimalAmount::sum(array_map(fn (\DOMElement $line): string => (string)$this->text('Importo', $line), $lines)));
        return $out;
    }

    /** @return list<Node> one line (DatiBeniServizi) */
    private function line(\DOMElement $line, int $position): array {
        $nature = $this->text('Natura', $line);
        $rate = $this->text('DatiIVA/Aliquota', $line);
        $out = [];
        $this->leaf($out, 'BT-126', (string)$position);
        $this->leaf($out, 'NAT-GROSS', $this->text('Importo', $line));
        $vat = [];
        $this->leaf($vat, 'BT-151', $this->category($nature, $rate));
        $this->leaf($vat, 'BT-152', $rate);
        $this->group($out, 'BG-30', $vat);
        $item = [];
        $this->leaf($item, 'BT-153', $this->text('Descrizione', $line));
        foreach (['Imposta' => $this->text('DatiIVA/Imposta', $line), 'Natura' => $nature, 'RiferimentoNormativo' => $this->text('RiferimentoNormativo', $line)] as $name => $value) {
            if ($value !== null) {
                $item[] = new Node('BG-32', 'ITEM_ATTRIBUTES', null, [], [
                    new Node('BT-160', 'Item_attribute_name', $name),
                    new Node('BT-161', 'Item_attribute_value', $value),
                ]);
            }
        }
        $this->group($out, 'BG-31', $item);
        return $out;
    }
}
