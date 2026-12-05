<?php
/** Fill the original rental agreement template without changing its terms or branding. */
function buildRentalAgreementWord(array $p, string $template): string {
    if (!is_readable($template)) {
        throw new RuntimeException('Rental agreement template missing.');
    }

    $temp = tempnam(sys_get_temp_dir(), 'docubiz-rental-');
    if ($temp === false) {
        throw new RuntimeException('Temporary file unavailable.');
    }

    $zip = new ZipArchive();
    $opened = false;

    try {
        if (!copy($template, $temp) || $zip->open($temp) !== true) {
            throw new RuntimeException('Cannot open template.');
        }

        $opened = true;
        $doc = new DOMDocument();
        $xml = $zip->getFromName('word/document.xml');
        if ($xml === false || !$doc->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('Invalid template XML.');
        }

        $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', $ns);

        $tables = iterator_to_array($xp->query('/w:document/w:body/w:tbl'));
        if (count($tables) !== 6) {
            throw new RuntimeException('Unexpected rental agreement template layout.');
        }

        $rows = fn($t) => iterator_to_array($xp->query('./w:tr', $t));
        $cells = fn($r) => iterator_to_array($xp->query('./w:tc', $r));
        $set = function ($cell, $value) use ($xp, $doc, $ns) {
            $value = preg_replace(
                '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
                '',
                (string)$value
            ) ?? '';

            $texts = iterator_to_array($xp->query('.//w:t', $cell));
            if ($texts) {
                $t = array_shift($texts);
                foreach ($texts as $extra) {
                    $extra->nodeValue = '';
                }
                $run = $t->parentNode;
            } else {
                $para = $xp->query('./w:p', $cell)->item(0);
                if (!$para) {
                    $para = $doc->createElementNS($ns, 'w:p');
                    $cell->appendChild($para);
                }
                $run = $doc->createElementNS($ns, 'w:r');
                $para->appendChild($run);
                $t = $doc->createElementNS($ns, 'w:t');
                $run->appendChild($t);
            }

            $lines = preg_split('/\R/u', $value);
            $t->textContent = array_shift($lines) ?? '';
            $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $after = $t;

            foreach ($lines as $line) {
                $br = $doc->createElementNS($ns, 'w:br');
                $run->insertBefore($br, $after->nextSibling);
                $after = $doc->createElementNS($ns, 'w:t');
                $after->textContent = $line;
                $after->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                $run->insertBefore($after, $br->nextSibling);
            }
        };

        $put = function ($table, $row, $cell, $value) use ($tables, $rows, $cells, $set) {
            $r = $rows($tables[$table]);
            $cs = $cells($r[$row]);
            $set($cs[$cell], $value);
        };

        $v = fn($key) => trim((string)($p[$key] ?? '')) !== '' ? (string)$p[$key] : '—';
        $date = fn($key) => !empty($p[$key]) ? date('F j, Y', strtotime($p[$key])) : '—';
        $time = fn($key) => !empty($p[$key]) ? date('g:i A', strtotime($p[$key])) : '—';
        $money = fn($n) => 'PHP ' . number_format((float)$n, 2, '.', ',');
        $pickup = $p['rental_type'] === 'Pickup';

        $put(0, 0, 1, $date('quote_date'));

        foreach (['client_name', 'company_name_address', 'email_address', 'contact_number'] as $i => $key) {
            $put(1, $i, 1, $v($key));
        }

        if ($pickup) {
            $put(2, 1, 0, 'Pickup Date:');
            $put(2, 1, 3, 'Return Date:');
            $put(2, 2, 0, 'Pickup Time:');
            $put(2, 2, 3, 'Return Time:');
            $put(2, 3, 0, 'Pickup Location:');
        }

        $put(2, 1, 1, $date('start_date'));
        $put(2, 1, 4, $date('due_date'));
        $put(2, 2, 1, $time('event_time'));
        $put(2, 2, 4, $time('rental_pullout_time'));
        $put(2, 3, 1, $v('location'));
        $put(2, 4, 1, $v('description'));

        $items = json_decode($p['rental_items'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($items) || !count($items)) {
            throw new RuntimeException('No saved rental items.');
        }

        $itemRows = $rows($tables[3]);
        $prototype = $itemRows[2]->cloneNode(true);
        $tables[3]->removeChild($itemRows[2]);

        foreach ($items as $item) {
            $r = $prototype->cloneNode(true);
            $cs = $cells($r);
            $set($cs[0], '- ' . $item['quantity'] . ' × ' . $item['name'] . ' (' . $item['unit'] . ')');
            $set($cs[1], $money($item['rate']));
            $set($cs[2], $money($item['total']));
            $tables[3]->appendChild($r);
        }

        $days = (int)$p['rental_days'];
        $subtotal = (float)$p['rental_subtotal'];
        $put(4, 0, 1, $money($subtotal));
        $put(4, 1, 0, $days . ($days === 1 ? ' DAY RENTAL DUE:' : ' DAYS RENTAL DUE:'));
        $put(4, 1, 1, $money($subtotal * $days));
        $put(4, 2, 1, $money($pickup ? 0 : $p['rental_delivery_fee']));
        $put(4, 3, 1, $money($p['quotation_total']));

        if (!$zip->addFromString('word/document.xml', $doc->saveXML()) || !$zip->close()) {
            throw new RuntimeException('Unable to write agreement.');
        }

        $opened = false;
        return $temp;
    } catch (Throwable $e) {
        if ($opened) {
            $zip->close();
        }
        @unlink($temp);
        throw $e;
    }
}
