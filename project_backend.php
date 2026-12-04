<?php
// Included by projects.php after login and database initialization.
require __DIR__ . "/project_config.php";
function dbProjectQuery($sql,$params=[]) {
    global $conn;
    $stmt=$conn->prepare($sql);
    if (!$stmt) throw new RuntimeException('Database preparation failed.');
    if ($params) $stmt->bind_param(str_repeat('s',count($params)),...$params);
    if (!$stmt->execute()) throw new RuntimeException('Database query failed.');
    return $stmt;
}
function dbProjectReply($data,$code=200) {
    http_response_code($code); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data,JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
function dbProjectText($data,$key,$max=255) {
    $v=$data[$key]??'';
    if (!is_string($v) && !is_numeric($v)) throw new InvalidArgumentException('Invalid '.$key);
    $v=trim((string)$v);
    if (mb_strlen($v)>$max) throw new InvalidArgumentException('Too long: '.$key);
    return $v;
}
function dbProjectDate($v) {
    if ($v==='') return null;
    $d=DateTime::createFromFormat('!Y-m-d',$v);
    if (!$d || $d->format('Y-m-d')!==$v) throw new InvalidArgumentException('Invalid date.');
    return $v;
}
function dbProjectTime($v) {
    if ($v==='') return null;
    if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$v)) throw new InvalidArgumentException('Invalid time.');
    return $v;
}
function dbProjectChoices($items,$allowed) {
    if (!is_array($items) || count($items)>count($allowed)) throw new InvalidArgumentException('Invalid selections.');
    foreach ($items as $item) if (!in_array($item,$allowed,true)) throw new InvalidArgumentException('Invalid selection.');
    return array_values(array_unique($items));
}
function dbProjectMenu($rows,$allowed) {
    if (!is_array($rows) || count($rows)>50) throw new InvalidArgumentException('Invalid menu rows.');
    $out=[];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new InvalidArgumentException('Invalid menu row.');
        $selection=$row['selection']??'';
        if (!in_array($selection,$allowed,true)) throw new InvalidArgumentException('Select a valid menu item.');
        $qty=filter_var($row['quantity']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
        if ($qty===false) throw new InvalidArgumentException('Invalid quantity.');
        $alt=dbProjectChoices($row['alternatives']??[],$allowed);
        if (in_array($selection,$alt,true)) throw new InvalidArgumentException('An alternative cannot equal the main selection.');
        $out[]=['selection'=>$selection,'alternatives'=>$alt,'quantity'=>$qty];
    }
    return json_encode($out,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
function dbProjectGet($id) {
    return dbProjectQuery('SELECT p.*,q.project_name AS source_quotation_name,q.quotation_number AS source_quotation_number FROM projects p LEFT JOIN projects q ON q.id=p.source_quotation_id WHERE p.id=?',[$id])->get_result()->fetch_assoc();
}
function contractMoney($data,$key) {
    $s=dbProjectText($data,$key,20);
    if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',$s)) throw new InvalidArgumentException('Enter a valid amount: '.$key);
    return (int)round((float)$s*100);
}
function cateringInclusions($items) {
    if (!is_array($items)||count($items)>100) throw new InvalidArgumentException('Too many inclusions (maximum 100).');
    $out=[];
    foreach ($items as $v) {
        if (!is_string($v)||trim($v)===''||mb_strlen(trim($v))>255) throw new InvalidArgumentException('Invalid inclusion (maximum 255 characters).');
        $out[]=trim($v);
    }
    return json_encode(array_values(array_unique($out)),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
function contractMenu($rows,$allowed,$catalog=null) {
    $base=json_decode(dbProjectMenu($rows,$allowed),true,512,JSON_THROW_ON_ERROR);
    $count=0;
    foreach ($base as $i=>&$r) {
        $qty=$r['quantity']; $count+=$qty;
        if ($qty>100 || $count>200) throw new InvalidArgumentException('Too many contract menu selections.');
        $options=$catalog===null?[$r['selection']]:($catalog[$r['selection']]??[]);
        $dishes=$rows[$i]['dishes']??null;
        if (!is_array($dishes)||count($dishes)!==$qty) throw new InvalidArgumentException('Select one dish or drink for every quantity slot.');
        foreach ($dishes as $dish) {
            if (!is_string($dish)||!in_array($dish,$options,true)) throw new InvalidArgumentException('Invalid dish or drink selection.');
        }
        if (count($options)>1 && count(array_unique($dishes))!==$qty) throw new InvalidArgumentException('Choose distinct dishes within each food category row.');
        $r['dishes']=array_values($dishes); $r['dish']=$r['dishes'][0]; $r['alternatives']=[];
    }
    unset($r);
    $json=json_encode($base,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    if (strlen($json)>65535) throw new InvalidArgumentException('Menu is too large to save.');
    return $json;
}
if (isset($_GET['project_detail'])) {
    try {
        $row=dbProjectGet((int)$_GET['project_detail']);
        if (!$row) dbProjectReply(['error'=>'Project not found.'],404);
        foreach (['food_selections','drink_selections','service_inclusions','rental_items'] as $key) $row[$key]=json_decode($row[$key]??'[]',true)?:[];
        dbProjectReply(['project'=>$row]);
    } catch(Throwable $e) { error_log($e->getMessage()); dbProjectReply(['error'=>'Unable to load project.'],500); }
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $json = strpos($_SERVER['CONTENT_TYPE']??'','application/json')===0;
    $data=$json?json_decode(file_get_contents('php://input'),true):$_POST;
    $transaction=false;
    try {
        if (!$isAdmin) throw new DomainException('Only admins may modify projects.');
        if (!is_array($data) || !is_string($data['csrf']??null) || !hash_equals($_SESSION['project_csrf'],$data['csrf'])) throw new DomainException('Invalid security token.');
        $action=$data['action']??'';
        $id=(int)($data['id']??$data['project_id']??0);
        $old=$id?dbProjectGet($id):null;
        if ($id && !$old) throw new InvalidArgumentException('Project not found.');
        if ($action==='delete' && $old) { if (dbProjectQuery('SELECT id FROM projects WHERE source_quotation_id=?',[$id])->get_result()->num_rows) throw new InvalidArgumentException('Delete the linked contract first.'); dbProjectQuery('DELETE FROM projects WHERE id=?',[$id]); }
        elseif ($action==='status' && $old) {
            $status=$data['status']??'';
            $progress=filter_var($data['progress']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100]]);
            if (!in_array($status,$statuses,true)||$progress===false) throw new InvalidArgumentException('Invalid status or progress.');
            dbProjectQuery('UPDATE projects SET status=?,progress=? WHERE id=?',[$status,$status==='Completed'?100:$progress,$id]);
        } elseif ($action==='save') {
            $type=dbProjectText($data,'project_type',50);
            if (!in_array($type,$projectTypes,true) && !($old && !$old['project_type'] && $type==='')) throw new InvalidArgumentException('Choose a project type.');
            if ($old && $old['project_type'] && $old['project_type']!==$type) throw new InvalidArgumentException('Existing document type cannot be changed.');
            $v=['project_type'=>$type?:null];
            foreach (['project_name'=>150,'client_name'=>150,'company_name_address'=>255,'contact_number'=>30,'email_address'=>150] as $k=>$max) $v[$k]=dbProjectText($data,$k,$max);
            if (!$v['project_name'] || (!$old && !$v['client_name'])) throw new InvalidArgumentException('Enter project and client names.');
            if ($v['email_address'] && !filter_var($v['email_address'],FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid email address.');
            $contract=$type==='Catering Contract of Agreement';
            $catering=$type==='Catering Quotation'||$contract;
            $agreement=$type==='Rental Service Agreement';
            $rental=$type==='Rental Quotation'||$agreement;
            if ($agreement) {
                if (!$v['client_name']) throw new InvalidArgumentException('Enter client name.');
                $raw=$data['source_quotation_id']??null;
                $source=($raw===null||$raw==='')?null:filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if ($source===false) throw new InvalidArgumentException('Invalid rental quotation.');
                if ($old && (int)$old['source_quotation_id']!==(int)$source) throw new InvalidArgumentException('The original quotation link cannot be changed.');
                if ($source!==null) {
                    $conn->begin_transaction(); $transaction=true;
                    $q=dbProjectQuery('SELECT * FROM projects WHERE id=? FOR UPDATE',[$source])->get_result()->fetch_assoc();
                    if (!$q||$q['project_type']!=='Rental Quotation'||(int)$q['terms_accepted']!==1||(!$old&&$q['status']==='Cancelled')) throw new InvalidArgumentException('Select an eligible rental quotation.');
                    if (dbProjectQuery('SELECT id FROM projects WHERE source_quotation_id=? AND id<>?',[$source,$id])->get_result()->num_rows) throw new InvalidArgumentException('This quotation already has an agreement.');
                }
                $v['source_quotation_id']=$source;
            }
            if ($contract) {
                $source=filter_var($data['source_quotation_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!$v['client_name']) throw new InvalidArgumentException('Enter client name.');
                if (!$source||($old && $old['source_quotation_id'] && (int)$old['source_quotation_id']!==$source)) throw new InvalidArgumentException('Select the original catering quotation.');
                $conn->begin_transaction(); $transaction=true;
                $q=dbProjectQuery('SELECT * FROM projects WHERE id=? FOR UPDATE',[$source])->get_result()->fetch_assoc();
                if (!$q||$q['project_type']!=='Catering Quotation'||(int)$q['terms_accepted']!==1||(!$old&&$q['status']==='Cancelled')) throw new InvalidArgumentException('Select an eligible catering quotation.');
                if (dbProjectQuery('SELECT id FROM projects WHERE source_quotation_id=? AND id<>?',[$source,$id])->get_result()->num_rows) throw new InvalidArgumentException('This quotation already has a contract.');
                $v['source_quotation_id']=$source;
                foreach (['contract_transportation','contract_taxes','contract_reservation','contract_downpayment'] as $key) $v[$key]=contractMoney($data,$key)/100;
                $price=contractMoney($data,'package_price');
                $total=$price+contractMoney($data,'contract_transportation')+contractMoney($data,'contract_taxes');
                $balance=$total-contractMoney($data,'contract_reservation')-contractMoney($data,'contract_downpayment');
                if ($price<=0||$total>999999999999||$balance<0) throw new InvalidArgumentException('Invalid contract total or payments exceed total.');
                $v['contract_balance']=$balance/100;
            }
            $v['event_type']=dbProjectText($data,'event_type',100)?:'Other';
            $v['start_date']=dbProjectDate(dbProjectText($data,'start_date',10));
            $v['due_date']=$catering?$v['start_date']:dbProjectDate(dbProjectText($data,'due_date',10));
            $v['event_time']=dbProjectTime(dbProjectText($data,'event_time',5));
            $v['location']=dbProjectText($data,'location');
            $v['description']=dbProjectText($data,'description',5000);
            $guest=$data['guest_count']??'';
            $v['guest_count']=($guest===''||$guest===null)?null:filter_var($guest,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100000]]);
            if ($v['guest_count']===false) throw new InvalidArgumentException('Invalid guest count.');
            if ($catering) {
                $v['food_serving_time']=dbProjectTime(dbProjectText($data,'food_serving_time',5));
                if (!in_array($v['event_type'],$eventTypes,true)||!$v['start_date']||!$v['event_time']||!$v['food_serving_time']||!$v['guest_count']||!$v['location']) throw new InvalidArgumentException('Complete required event details.');
                foreach (['celebrant_name','motif_theme'] as $k) $v[$k]=dbProjectText($data,$k,150);
                $v['package_name']=dbProjectText($data,'package_name',150)?:null;
                $pkg=null;
                foreach ($packages as $p) if ($p['name']===$v['package_name']) $pkg=$p;
                if (!$contract && $v['package_name'] && (!$pkg||$pkg['event_type']!==$v['event_type'])) throw new InvalidArgumentException('Invalid package for event type.');
                $v['package_price']=$contract?$price/100:($pkg['price']??null);
                $v['food_selections']=$contract?contractMenu($data['food_selections']??[],$foods,$contractFoodCatalog):dbProjectMenu($data['food_selections']??[],$foods);
                $v['drink_selections']=$contract?contractMenu($data['drink_selections']??[],$drinks):dbProjectMenu($data['drink_selections']??[],$drinks);
                if ($contract && array_sum(array_column(json_decode($v['food_selections'],true),'quantity'))+array_sum(array_column(json_decode($v['drink_selections'],true),'quantity'))>200) throw new InvalidArgumentException('Maximum 200 food and drink selections per contract.');
                $v['service_inclusions']=cateringInclusions($data['service_inclusions']??[]);
                $total=$contract?number_format($total/100,2,'.',''):dbProjectText($data,'quotation_total',20);
                if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',$total)||(float)$total<=0) throw new InvalidArgumentException('Enter a valid quotation total.');
                if (($data['terms_accepted']??false)!==true) throw new InvalidArgumentException('Accept the terms and conditions.');
                $v['quotation_total']=$total;
                $v['quote_date']=$old['quote_date']??$projectConfig['today'];
                $v['terms_accepted']=1;
                $v['terms_accepted_at']=(new DateTime('now',new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
            }
            if ($rental) {
                $v['event_type']='Other';
                $v['rental_type']=dbProjectText($data,'rental_type',10);
                if (!in_array($v['rental_type'],['Pickup','Delivery'],true)) throw new InvalidArgumentException('Select pickup or delivery.');
                $fee=$v['rental_type']==='Delivery'?dbProjectText($data,'rental_delivery_fee',20):'0';
                if (($data['terms_accepted']??false)!==true) throw new InvalidArgumentException('Accept the rental terms and conditions.');
                $v['terms_accepted']=1;
                $v['terms_accepted_at']=(new DateTime('now',new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
                $v['rental_pullout_time']=dbProjectTime(dbProjectText($data,'rental_pullout_time',5));
                if (!$v['start_date'] || !$v['due_date'] || !$v['event_time'] || !$v['rental_pullout_time'] || ($v['rental_type']==='Delivery' && !$v['location'])) throw new InvalidArgumentException('Complete all rental details.');
                if ($v['due_date'].' '.$v['rental_pullout_time'] <= $v['start_date'].' '.$v['event_time']) throw new InvalidArgumentException('Pull-out must be after delivery.');
                if (!is_array($data['rental_items']??null)) throw new InvalidArgumentException('Invalid rental items.');
                $calc=rentalCalculation($data['rental_items'],$v['start_date'].' '.$v['event_time'],$v['due_date'].' '.$v['rental_pullout_time'],$fee);
                $v['rental_delivery_fee']=$calc['delivery_fee'];
                $v['rental_items']=json_encode($calc['items'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                $v['rental_days']=$calc['days']; $v['rental_subtotal']=$calc['subtotal']; $v['quotation_total']=$calc['total'];
                $v['quote_date']=$old['quote_date']??$projectConfig['today'];
            }
            if (!$transaction) { $conn->begin_transaction(); $transaction=true; }
            if ($old) {
                $set=implode(',',array_map(fn($k)=>"`$k`=?",array_keys($v)));
                dbProjectQuery("UPDATE projects SET $set WHERE id=?",array_merge(array_values($v),[$id]));
            } else {
                $v['user_id']=$userId; $v['status']='Planned'; $v['progress']=0;
                $cols=implode(',',array_map(fn($k)=>"`$k`",array_keys($v)));
                $marks=implode(',',array_fill(0,count($v),'?'));
                dbProjectQuery("INSERT INTO projects ($cols) VALUES ($marks)",array_values($v));
                $id=$conn->insert_id;
            }
            if (($catering || $rental) && empty($old['quotation_number'])) dbProjectQuery('UPDATE projects SET quotation_number=? WHERE id=?',[sprintf($agreement?'LVA-%s-%03d':($contract?'LVC-%s-%03d':'LVQ-%s-%03d'),substr($v['quote_date'],0,4),$id),$id]);
            $conn->commit(); $transaction=false;
        } else throw new InvalidArgumentException('Invalid action.');
        if ($json) dbProjectReply(['success'=>true,'id'=>$id]);
        redirectProjects();
    } catch(Throwable $e) {
        if ($transaction) $conn->rollback();
        $known=$e instanceof InvalidArgumentException||$e instanceof DomainException;
        $error=$known?$e->getMessage():'Unable to save project.';
        if (!$known) error_log($e->getMessage());
        $code=$e instanceof DomainException?403:($known?422:500);
        if ($json) dbProjectReply(['error'=>$error],$code);
        http_response_code($code);
    }
}
