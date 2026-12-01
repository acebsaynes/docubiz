<?php
/** Generate a genuine DOCX using the supplied LuckyFive contract, without changing the template on disk. */
function buildContractWord(array $project, string $template): string {
    if (!is_readable($template)) throw new RuntimeException('Contract Word template not found.');
    $temp=tempnam(sys_get_temp_dir(),'docubiz-contract-');
    if ($temp===false) throw new RuntimeException('Temporary file unavailable.');
    $zip=new ZipArchive(); $opened=false;
    try {
        if (!copy($template,$temp)||$zip->open($temp)!==true) throw new RuntimeException('Unable to open Word template.');
        $opened=true;
        $xml=$zip->getFromName('word/document.xml');
        $doc=new DOMDocument();
        if ($xml===false||!$doc->loadXML($xml,LIBXML_NONET)) throw new RuntimeException('Invalid Word document XML.');
        $ns='http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $xp=new DOMXPath($doc); $xp->registerNamespace('w',$ns);
        $body=$xp->query('/w:document/w:body')->item(0);
        $tables=iterator_to_array($xp->query('./w:tbl',$body));
        $paragraphs=iterator_to_array($xp->query('./w:p',$body));
        if (count($tables)!==6||count($paragraphs)<7) throw new RuntimeException('Unexpected contract template layout.');
        $rows=fn($t)=>iterator_to_array($xp->query('./w:tr',$t));
        $cells=fn($r)=>iterator_to_array($xp->query('./w:tc',$r));
        $texts=fn($node)=>iterator_to_array($xp->query('.//w:t',$node));
        $clean=static fn($v)=>preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',(string)$v)??'';
        $put=function($node,$value)use($doc,$clean){
            $value=$clean($value);
            // Preserve the original run styling, including bold labels and red balance text.
            // A newline becomes a Word line break, not raw XML or a hidden control character.
            $lines=preg_split('/\R/u',$value);
            while($node->firstChild)$node->removeChild($node->firstChild);
            $node->appendChild($doc->createTextNode(array_shift($lines)??''));
            $node->setAttributeNS('http://www.w3.org/XML/1998/namespace','xml:space','preserve');
            $run=$node->parentNode; $after=$node;
            foreach($lines as $line){
                $br=$doc->createElementNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main','w:br');
                $run->insertBefore($br,$after->nextSibling);
                $t=$doc->createElementNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main','w:t');
                $t->setAttributeNS('http://www.w3.org/XML/1998/namespace','xml:space','preserve');
                $t->appendChild($doc->createTextNode($line)); $run->insertBefore($t,$br->nextSibling); $after=$t;
            }
        };
        $replace=function($node,$needle,$value)use($texts,$put){
            $matches=array_values(array_filter($texts($node),fn($t)=>$t->textContent===$needle));
            if(count($matches)!==1)throw new RuntimeException('Contract placeholder missing: '.$needle);
            $put($matches[0],$value);
        };
        $setCell=function($node,$value)use($texts,$put){
            $ts=$texts($node);if(!$ts)throw new RuntimeException('Template cell missing text run.');
            $put($ts[0],$value);foreach(array_slice($ts,1) as $t)$put($t,'');
        };
        $v=static fn($k,$fallback='—')=>isset($project[$k])&&trim((string)$project[$k])!==''?(string)$project[$k]:$fallback;
        $date=static fn($k)=>!empty($project[$k])?date('F j, Y',strtotime($project[$k])):'—';
        $time=static fn($k)=>!empty($project[$k])?date('g:i A',strtotime($project[$k])):'—';
        $money=static fn($k)=>'PHP '.number_format((float)($project[$k]??0),2,'.',',');
        // The first four labeled client paragraphs contain one value run each.
        $clientPrototype=$paragraphs[3]->cloneNode(true);
        foreach(['client_name','company_name_address','contact_number','email_address'] as $i=>$key) $replace($paragraphs[3+$i],'placeholder text',$v($key));
        // Add the summary's identifying references using the existing client-label style.
        foreach(['Project Name:'=>$v('project_name'),'Contract Number:'=>$v('quotation_number'),'Source Quotation:'=>$v('source_quotation_number')] as $label=>$value){
            $p=$clientPrototype->cloneNode(true);$ts=$texts($p);$put($ts[0],$label);$replace($p,'placeholder text',$value);$body->insertBefore($p,$paragraphs[3]);
        }
        // Table 0: event details, two original cells per row.
        $event=[[$date('start_date'),$v('event_type')],[$v('celebrant_name'),$v('guest_count')],[$time('event_time'),$time('food_serving_time')],[$v('motif_theme'),$v('location')]];
        $er=$rows($tables[0]);if(count($er)!==5)throw new RuntimeException('Unexpected event details table.');
        foreach($event as $i=>$pair){$cs=$cells($er[$i+1]);foreach($pair as $j=>$value)$replace($cs[$j],'placeholder text',$value);}
        if(!empty($project['description'])){
            $p=$clientPrototype->cloneNode(true);$ts=$texts($p);$put($ts[0],'Description/Notes:');$replace($p,'placeholder text',$v('description'));$body->insertBefore($p,$tables[0]->nextSibling);
        }
        // Table 1: create as many food/drink rows as the saved agreement contains.
        $menuRows=$rows($tables[1]);if(count($menuRows)!==5)throw new RuntimeException('Unexpected catering details table.');
        $foodPrototype=$menuRows[1]->cloneNode(true);$drinkPrototype=$menuRows[3]->cloneNode(true);
        foreach(array_slice($menuRows,1) as $r)$tables[1]->removeChild($r);
        foreach(['food_selections'=>$foodPrototype,'drink_selections'=>$drinkPrototype] as $key=>$prototype){
            $entries=json_decode($project[$key]??'[]',true,512,JSON_THROW_ON_ERROR);if(!is_array($entries))throw new RuntimeException('Invalid saved menu.');
            $kind=$key==='food_selections'?'Food':'Drink';
            foreach(array_values($entries) as $i=>$entry){
                $r=$prototype->cloneNode(true);$cs=$cells($r);$qty=(int)($entry['quantity']??1);
                $setCell($cs[0],$qty.' '.($entry['selection']??$kind).':');
                $dish=$entry['dish']??$entry['selection']??'—';
                $display=is_array($entry['dishes']??null)?implode(', ',$entry['dishes']):(($qty>1?$qty.' × ':'').$dish);
                $setCell($cs[1],$display);$tables[1]->appendChild($r);
            }
        }
        if(count($rows($tables[1]))===1){$r=$foodPrototype->cloneNode(true);$cs=$cells($r);$setCell($cs[0],'Menu:');$setCell($cs[1],'None selected');$tables[1]->appendChild($r);}
        // Table 2: two columns of inclusions, expanded dynamically.
        $ir=$rows($tables[2]);if(count($ir)!==3)throw new RuntimeException('Unexpected inclusions table.');
        $proto=$ir[1]->cloneNode(true);foreach(array_slice($ir,1) as $r)$tables[2]->removeChild($r);
        $inclusions=json_decode($project['service_inclusions']??'[]',true,512,JSON_THROW_ON_ERROR);
        if(!is_array($inclusions))throw new RuntimeException('Invalid saved inclusions.');
        $inclusions=array_values($inclusions);$half=max(1,(int)ceil(count($inclusions)/2));
        for($i=0;$i<$half;$i++){
            $r=$proto->cloneNode(true);$cs=$cells($r);
            $setCell($cs[0],isset($inclusions[$i])?'– '.$inclusions[$i]:($i===0?'None selected':''));
            $setCell($cs[1],isset($inclusions[$i+$half])?'– '.$inclusions[$i+$half]:'');$tables[2]->appendChild($r);
        }
        // Tables 3 and 4: retain the labels, bold/underlined amounts and red balance.
        $cash=$rows($tables[3]);foreach(['package_price','contract_transportation','contract_taxes'] as $i=>$key)$replace($cash[$i+1],'placeholder text',$money($key));
        $replace($cash[4],'X.XX',number_format((float)$project['quotation_total'],2,'.',','));
        $pay=$rows($tables[4]);foreach(['contract_reservation','contract_downpayment','contract_balance'] as $i=>$key)$replace($pay[$i+1],'placeholder text',$money($key));
        // Keep signature table rows together so signature lines do not become separated from labels.
        $signatureRows=$rows($tables[5]);foreach($signatureRows as $i=>$r){
            $pr=$xp->query('./w:trPr',$r)->item(0);if(!$pr){$pr=$doc->createElementNS($ns,'w:trPr');$r->insertBefore($pr,$xp->query('./w:tc',$r)->item(0));}
            if(!$xp->query('./w:cantSplit',$pr)->length)$pr->appendChild($doc->createElementNS($ns,'w:cantSplit'));
            if($i===count($signatureRows)-1)continue;
            foreach($xp->query('.//w:p',$r) as $p){$pp=$xp->query('./w:pPr',$p)->item(0);if(!$pp){$pp=$doc->createElementNS($ns,'w:pPr');$p->insertBefore($pp,$p->firstChild);}if(!$xp->query('./w:keepNext',$pp)->length)$pp->insertBefore($doc->createElementNS($ns,'w:keepNext'),($xp->query('./w:pStyle',$pp)->item(0)?->nextSibling)??$pp->firstChild);}
        }
        if(!$zip->addFromString('word/document.xml',$doc->saveXML())||!$zip->close())throw new RuntimeException('Unable to save contract DOCX.');
        $opened=false;return $temp;
    } catch(Throwable $e){if($opened)$zip->close();if(is_file($temp))unlink($temp);throw $e;}
}
