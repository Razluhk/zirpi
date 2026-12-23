<?php

/**
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Zirpi\Reader;

use OCA\Zirpi\Model\Node;

/**
 * What the ordinary and the simplified FatturaPA have in common: both schemas
 * write addresses, names, attachments and the Natura codes the same way. For
 * a class that uses XmlHelpers.
 */
trait FatturaPaParts {
    /** Natura (first part) => VAT category (BT-118), after the official table. */
    private const NATURE_CATEGORIES = [
        'N1' => 'Z', 'N2' => 'E', 'N3.1' => 'G', 'N3.2' => 'K', 'N3.3' => 'G', 'N3.4' => 'G',
        'N3.5' => 'G', 'N3.6' => 'K', 'N3' => 'G', 'N4' => 'E', 'N5' => 'E', 'N6' => 'AE',
    ];

    /**
     * Invoices per file. Each body repeats the header's parties on the page,
     * so the count bounds what one file can make the renderer write.
     */
    public const MAX_BODIES = 50;

    /** The SdI recipient code, unless it is the placeholder for "by PEC" (0000000). */
    private function codiceDestinatario(\DOMElement $buyer): ?string {
        $code = $this->text('../DatiTrasmissione/CodiceDestinatario', $buyer);
        return $code === null || trim($code, '0') === '' ? null : $code;
    }

    /** @return list<Node> */
    private function address(?\DOMElement $place, string $role): array {
        if ($place === null) {
            return [];
        }
        $ids = [
            'seller' => ['BT-35', 'BT-36', 'BT-37', 'BT-38', 'BT-39', 'BT-40'],
            'buyer' => ['BT-50', 'BT-51', 'BT-52', 'BT-53', 'BT-54', 'BT-55'],
            'delivery' => ['BT-75', 'BT-76', 'BT-77', 'BT-78', 'BT-79', 'BT-80'],
        ][$role];
        $out = [];
        foreach (['Indirizzo', 'NumeroCivico', 'Comune', 'CAP', 'Provincia', 'Nazione'] as $i => $field) {
            $this->leaf($out, $ids[$i], $this->text($field, $place));
        }
        return $out;
    }

    /** @return list<Node> */
    private function attachment(\DOMElement $attachment): array {
        $out = [];
        $this->leaf($out, 'BT-122', $this->text('NomeAttachment', $attachment));
        $this->leaf($out, 'BT-123', $this->text('DescrizioneAttachment', $attachment));
        $content = $this->text('Attachment', $attachment);
        if ($content !== null) {
            $attrs = ['filename' => (string)$this->text('NomeAttachment', $attachment)];
            $format = $this->text('FormatoAttachment', $attachment);
            if ($format !== null) {
                $attrs['mime_code'] = $format;
            }
            $out[] = new Node('BT-125', 'Attached_document', $content, $attrs);
        }
        return $out;
    }

    /** VAT category of a rate and an optional Natura code. */
    private function category(?string $nature, ?string $rate): ?string {
        if ($nature !== null && $nature !== '') {
            return self::NATURE_CATEGORIES[$nature] ?? self::NATURE_CATEGORIES[substr($nature, 0, 2)] ?? null;
        }
        return $rate === null ? null : 'S';
    }

    /** Denominazione, or Titolo Nome Cognome of a person. */
    private function name(?\DOMElement $registry): ?string {
        if ($registry === null) {
            return null;
        }
        return $this->text('Denominazione', $registry)
            ?? $this->join([$this->text('Titolo', $registry), $this->text('Nome', $registry), $this->text('Cognome', $registry)], ' ');
    }
}
