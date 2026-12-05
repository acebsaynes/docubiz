<?php
// Scheduled stock usage, not a physical check-out/return ledger.
require_once __DIR__.'/rental_catalog.php';
function rsCatalogNames(): array {
    $names=[]; foreach(rentalCatalog() as $category=>$items) foreach($items as $item) $names[$item['name']]=$category;
    return $names;
}
function rsRows($conn, string $sql): array {
    $r=$conn->query($sql); if (!$r) throw new RuntimeException('Rental stock query failed.');
    $rows=$r->fetch_all(MYSQLI_ASSOC); $r->free(); return $rows;
}
function rsNow(): DateTimeImmutable {return new DateTimeImmutable('now',new DateTimeZone('Asia/Manila'));}
function rsPeriod(array $p): ?array {
    $z=new DateTimeZone('Asia/Manila'); $out=[];
    foreach([['start_date','event_time'],['due_date','rental_pullout_time']] as [$date,$time]) {
        $d=$p[$date]??''; $t=$p[$time]??'';
        if (!is_string($d)||!is_string($t)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d)||!preg_match('/^\d{2}:\d{2}(?::\d{2})?$/D',$t)) return null;
        if(strlen($t)===5)$t.=':00';
        $v=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',"$d $t",$z);
        if(!$v||$v->format('Y-m-d H:i:s')!=="$d $t")return null;
        $out[]=$v;
    }
    return $out[1]>$out[0]?$out:null;
}
function rsCalculate(array $inventory,array $mappings,array $agreements,DateTimeImmutable $now): array {
    $stock=[]; $links=[]; $unmapped=[]; $invalid=[]; $active=0; $catalog=rsCatalogNames();
    foreach($inventory as $i){$id=(int)$i['id'];$stock[$id]=['total'=>$i['quantity']===null?null:(int)$i['quantity'],'in_use'=>0,'available'=>null,'shortage'=>0];}
    // The current rental catalog uses one of each linked physical component per rented unit.
    // Ignore legacy units_per_rental values: a price or stock count entered there must
    // never multiply the rental quantity. Rates, line totals and rental days are billing only.
    foreach($mappings as $m){$id=(int)$m['inventory_id'];$name=$m['rental_name'];if(isset($stock[$id],$catalog[$name]))$links[$name][$id]=true;}
    foreach($agreements as $p){
        if(($p['project_type']??'')!=='Rental Service Agreement'||in_array($p['status']??'', ['Cancelled','Completed'],true))continue;
        $period=rsPeriod($p); if(!$period){$invalid[]=(int)$p['id'];continue;}
        if($now<$period[0]||$now>=$period[1])continue;
        $active++;
        $rows=json_decode((string)($p['rental_items']??''),true);
        if(!is_array($rows)||!$rows){$invalid[]=(int)$p['id'];continue;}
        foreach($rows as $r){
            if(!is_array($r)||!is_string($r['name']??null)){ $invalid[]=(int)$p['id'];continue; }
            $qty=filter_var($r['quantity']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
            if($qty===false){$invalid[]=(int)$p['id'];continue;}
            $name=$r['name'];
            if(empty($links[$name])){$unmapped[$name]=($unmapped[$name]??0)+$qty;continue;}
            foreach($links[$name] as $id=>$_)$stock[$id]['in_use']+=$qty;
        }
    }
    foreach($stock as &$v){if($v['total']!==null){$v['available']=max(0,$v['total']-$v['in_use']);$v['shortage']=max(0,$v['in_use']-$v['total']);}}unset($v);
    return ['stock'=>$stock,'unmapped'=>$unmapped,'invalid'=>array_values(array_unique($invalid)),'active'=>$active,'as_of'=>$now->format('Y-m-d H:i:s'),'partial'=>(bool)($unmapped||$invalid)];
}
function rsSnapshot($conn,?array $inventory=null): array {
    $inventory=$inventory??rsRows($conn,'SELECT id,quantity FROM inventory_items');
    $links=rsRows($conn,'SELECT rental_name,inventory_id FROM rental_inventory_links');
    $projects=rsRows($conn,"SELECT id,project_type,status,start_date,due_date,event_time,rental_pullout_time,rental_items FROM projects WHERE project_type='Rental Service Agreement' AND status NOT IN ('Cancelled','Completed')");
    return rsCalculate($inventory,$links,$projects,rsNow());
}
