<?php
session_start();
if(empty($_SESSION['user_id'])){header('Location: login.php');exit;}
require __DIR__.'/db.php';
require_once __DIR__.'/rental_stock.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$uid=(int)$_SESSION['user_id'];$s=$conn->prepare('SELECT role FROM users WHERE id=?');$s->bind_param('i',$uid);$s->execute();$account=$s->get_result()->fetch_assoc();$s->close();
if(($account['role']??'')!=='admin'){http_response_code(403);exit('Admin access required.');}
function rmEscape($v){return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
if(empty($_SESSION['rental_mapping_csrf']))$_SESSION['rental_mapping_csrf']=bin2hex(random_bytes(32));
$csrf=$_SESSION['rental_mapping_csrf'];$names=rsCatalogNames();$selected=$_GET['item']??array_key_first($names);
if(!is_string($selected)||!isset($names[$selected]))$selected=array_key_first($names);
$error='';$message='';
try{
 $inventory=rsRows($conn,'SELECT id,product_name,product_code,category,description,unit,quantity FROM inventory_items ORDER BY product_name,description,id');
 $lookup=[];foreach($inventory as $i)$lookup[(int)$i['id']]=$i;
 $links=rsRows($conn,'SELECT rental_name,inventory_id,units_per_rental FROM rental_inventory_links');
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf'])){http_response_code(403);exit('Invalid request token.');}
  $selected=$_POST['rental_name']??''; if(!is_string($selected)||!isset($names[$selected]))throw new InvalidArgumentException('Invalid rental item.');
  $ids=$_POST['inventory_id']??[];
  if(!is_array($ids)||count($ids)>50)throw new InvalidArgumentException('Invalid mapping rows.');
  $new=[];foreach($ids as $id){$id=filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id||!isset($lookup[$id])||isset($new[$id]))throw new InvalidArgumentException('Select distinct inventory records.');$new[$id]=1;}
  $conn->begin_transaction();try{
   $s=$conn->prepare('DELETE FROM rental_inventory_links WHERE rental_name=?');$s->bind_param('s',$selected);$s->execute();$s->close();
   $s=$conn->prepare('INSERT INTO rental_inventory_links(rental_name,inventory_id,units_per_rental) VALUES(?,?,?)');foreach($new as $id=>$factor){$s->bind_param('sii',$selected,$id,$factor);$s->execute();}$s->close();$conn->commit();
  }catch(Throwable $e){$conn->rollback();throw $e;}
  header('Location: rental_inventory_mapping.php?item='.rawurlencode($selected).'&saved=1');exit;
 }
 if(isset($_GET['saved']))$message='Rental inventory links saved.';
}catch(Throwable $e){error_log($e->getMessage());$error=$e instanceof InvalidArgumentException?$e->getMessage():'Unable to load or save rental inventory links. Check the SQL migration.';}
if(!is_string($selected)||!isset($names[$selected]))$selected=array_key_first($names);
$links=$links??[];$inventory=$inventory??[];$byName=[];foreach($links as $l)$byName[$l['rental_name']][]=$l;
$existing=$byName[$selected]??[];
$legacyFactors=count(array_filter($existing,static function($link){return (int)$link['units_per_rental']!==1;}));
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>DocuBiz - Rental Inventory Links</title><link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet"><style>
*{box-sizing:border-box}body{margin:0;background:#d5dad9;color:#202c3d;font:14px/1.6 Poppins,sans-serif}header{background:#122b49;color:white;padding:15px 24px;display:flex;justify-content:space-between;align-items:center}header a{color:white}main{max-width:1050px;margin:24px auto;padding:0 16px}section{background:white;padding:24px;border-radius:12px;margin:16px 0}h1,h2{font-weight:500;margin:0 0 10px}h1{font-size:26px}h2{font-size:19px}p{margin:8px 0 16px}label{display:block;font-size:13px;margin-bottom:5px}select,input,button{font:inherit;border:1px solid #d5d9de;border-radius:8px;padding:9px 12px;background:white;color:#202c3d;min-width:0}select{width:100%}button{cursor:pointer}button.primary{background:#72dbd9;border-color:#72dbd9;color:#122b49}.mapping-row{display:grid;grid-template-columns:minmax(0,1fr) 130px 40px;align-items:end;gap:10px;margin:12px 0}.mapping-row input{width:100%}.actions{display:flex;justify-content:flex-end;gap:10px;margin-top:20px}.err{color:#a52b2b}.success{color:#17604e}.muted{color:#687880;font-size:12px}a{color:#122b49}@media(max-width:550px){.mapping-row{grid-template-columns:minmax(0,1fr) 80px 36px}section{padding:16px}}
</style></head><body><header><strong>DocuBiz</strong><a href="inventory.php">Back to Inventory</a></header><main><h1>Rental Inventory Links</h1><section><p>Choose the physical inventory records used by each rental catalog item. Every linked record is consumed together: for a fork and spoon set, link one fork and one spoon. Do not link alternative colors as separate components unless every rental actually uses them together.</p><p class="muted"><?= count(array_intersect_key($byName,$names)) ?> of <?= count($names) ?> rental catalog items linked. Changing links recalculates all current rental usage, including existing agreements. Confirm the correct physical variants before saving. Each linked component uses the rented quantity only, never its price.</p><form method="get" id="loadMapping"><label for="item">Rental catalog item</label><select id="item" name="item"><?php foreach($names as $name=>$category): ?><option value="<?= rmEscape($name) ?>" <?= $name===$selected?'selected':'' ?>><?= rmEscape($category.' — '.$name.(empty($byName[$name])?' (Unlinked)':' (Linked)')) ?></option><?php endforeach; ?></select><div class="actions"><button type="submit">Load item</button></div></form></section>
<section><h2><?= rmEscape($selected) ?></h2><?php if($error): ?><p class="err"><?= rmEscape($error) ?></p><?php endif; ?><?php if($message): ?><p class="success"><?= rmEscape($message) ?></p><?php endif; ?>
<?php if($legacyFactors): ?><p class="muted">Previous multiplier values are ignored by the corrected stock calculator. Saving these links resets them to 1.</p><?php endif; ?>
<form method="post" id="mappingForm"><input type="hidden" name="csrf" value="<?= rmEscape($csrf) ?>"><input type="hidden" name="rental_name" value="<?= rmEscape($selected) ?>"><div id="mappingRows"></div><button type="button" id="addMapping">+ Add inventory component</button><p class="muted">Each link uses one inventory unit per rented unit. For example, renting 100 chairs uses 100 chairs, not the rental price or 100 multiplied by the rental days. For ordinary items choose only one matching inventory record; add multiple links only for distinct components used together. Removing every component leaves the catalog item unlinked and will flag incomplete availability if it is rented.</p><div class="actions"><button type="button" id="discardMapping">Cancel</button><button type="submit" class="primary" id="saveMapping" disabled>Save Links</button></div></form></section></main>
<script src="record_confirmation.js?v=<?= (int)@filemtime(__DIR__.'/record_confirmation.js') ?>"></script><script>
const inventory=<?= json_encode($inventory,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const existing=<?= json_encode($existing,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const form=document.getElementById('mappingForm'), rows=document.getElementById('mappingRows');
function addRow(link={}){const row=document.createElement('div');row.className='mapping-row';const a=document.createElement('label');a.textContent='Inventory record';const select=document.createElement('select');select.name='inventory_id[]';select.required=true;select.add(new Option('Choose inventory record',''));for(const i of inventory){select.add(new Option([i.product_name,i.description,i.unit,i.product_code,'Total: '+(i.quantity??'Unconfirmed')].filter(Boolean).join(' · '),i.id));}select.value=String(link.inventory_id??'');a.append(select);const b=document.createElement('label');b.textContent='Units per rented item';const units=document.createElement('input');units.type='text';units.readOnly=true;units.value='1';units.setAttribute('aria-label','Fixed units per rented item');b.append(units);const remove=document.createElement('button');remove.type='button';remove.textContent='×';remove.setAttribute('aria-label','Remove component');remove.onclick=()=>row.remove();row.append(a,b,remove);rows.append(row);}
existing.forEach(addRow);document.getElementById('addMapping').onclick=()=>{if(rows.children.length<50)addRow();};
if(window.DocubizConfirm)document.getElementById('saveMapping').disabled=false;
const currentLinks=()=>JSON.stringify([...rows.children].map(r=>[r.querySelector('select').value,r.querySelector('input').value]));
const originalLinks=currentLinks();
const loadForm=document.getElementById('loadMapping');loadForm.addEventListener('submit',async e=>{if(originalLinks===currentLinks())return;e.preventDefault();if(window.DocubizConfirm&&await DocubizConfirm.request('Discard changes?','Unsaved mapping changes will be lost.','Discard'))HTMLFormElement.prototype.submit.call(loadForm);});
form.addEventListener('submit',async e=>{e.preventDefault();if(!window.DocubizConfirm||!form.reportValidity())return;const ok=await DocubizConfirm.request('Save rental links?',rows.children.length?'These links will apply to all current and future agreements for this rental item.':'Remove all links for this rental item? Usage will be unconfirmed.','Save Links');if(ok&&form.reportValidity())HTMLFormElement.prototype.submit.call(form);});
document.getElementById('discardMapping').onclick=async()=>{if(window.DocubizConfirm&&await DocubizConfirm.request('Discard changes?','Unsaved mapping changes will be lost.','Discard'))location.href='inventory.php';};
document.querySelector('header a').addEventListener('click',async e=>{e.preventDefault();if(window.DocubizConfirm&&await DocubizConfirm.request('Discard changes?','Unsaved mapping changes will be lost.','Discard'))location.href='inventory.php';});
</script></body></html>
