<?php
session_start();
if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit;
}
require_once "db.php";
require_once __DIR__."/rental_stock.php";
if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    exit("Database connection is unavailable. Please check db.php.");
}
$userId = (int) $_SESSION["user_id"];
$displayName = trim($_SESSION["user_name"] ?? $_SESSION["full_name"] ?? $_SESSION["user_email"] ?? $_SESSION["email"] ?? "User");
if ($displayName === "") $displayName = "User";
$userRoleSession = strtolower(trim($_SESSION["user_role"] ?? $_SESSION["role"] ?? "user"));
$isAdmin = ($userRoleSession === "admin");
$displayRole = $isAdmin ? "Admin Staff" : "User";
$avatarText = strtoupper(substr($displayName, 0, 2));
function inventoryEscape($value) { return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8"); }
$roleStmt = $conn->prepare("SELECT role FROM users WHERE id=?");
$roleStmt->bind_param("i", $userId); $roleStmt->execute();
$account = $roleStmt->get_result()->fetch_assoc(); $roleStmt->close();
if (!$account) { http_response_code(403); exit("Account unavailable."); }
$isAdmin = $account['role'] === 'admin';
$displayRole = $isAdmin ? "Admin Staff" : "User";
// Refresh calculated quantities without disturbing selection or open edit dialogs.
if ($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['stock']??'')==='1') {
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: private, no-store');
    try { echo json_encode(rsSnapshot($conn),JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR); }
    catch(Throwable $e){error_log($e->getMessage());http_response_code(503);echo json_encode(['error'=>'Rental availability unavailable.']);}
    exit;
}
if (empty($_SESSION['inventory_csrf'])) $_SESSION['inventory_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['inventory_csrf'];
$categories = ["Baking Supplies", "Beverages", "Condiments", "Dairy", "Dry Goods", "Meat & Poultry"];
$locations = ["Main Storage", "Cold Storage"];
$errorMessage = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) { http_response_code(403); exit('Invalid request token.'); }
    if (in_array($_POST['action'] ?? '', ['edit_item','delete_selected'], true) && !$isAdmin) { http_response_code(403); exit('Admin access required.'); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['add_item','edit_item'], true)) {
    $editing = $_POST['action'] === 'edit_item';
    $name = trim($_POST['product_name'] ?? ''); $category = trim($_POST['category'] ?? '');
    $description = trim($_POST['description'] ?? ''); $unit = trim($_POST['unit'] ?? '');
    $location = trim($_POST['location'] ?? ''); $date = trim($_POST['supply_date'] ?? '');
    $raw = trim($_POST['quantity'] ?? ''); $quantity = $raw === '' ? null : filter_var($raw, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>2147483647]]);
    $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
    $dateValue = $date === '' ? null : $date;
    if (!$name || !$category || strlen($name)>150 || strlen($category)>100 || strlen($description)>255 || strlen($unit)>30 || strlen($location)>100 || $quantity===false || ($editing && (!$id || $id<1)) || ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))))) {
        $errorMessage = 'Please enter valid inventory details.';
    } else {
        try {
            $conn->begin_transaction();
            if ($editing) {
                $stmt=$conn->prepare('UPDATE inventory_items SET product_name=?,category=?,description=?,unit=?,quantity=?,location=?,supply_date=?,quantity_note=IF(? IS NULL,quantity_note,NULL) WHERE id=?');
                $stmt->bind_param('ssssissii',$name,$category,$description,$unit,$quantity,$location,$dateValue,$quantity,$id);
            } else {
                $stmt=$conn->prepare('INSERT INTO inventory_items (user_id,product_name,category,description,unit,quantity,location,supply_date) VALUES (?,?,?,?,?,?,?,?)');
                $stmt->bind_param('issssiss',$userId,$name,$category,$description,$unit,$quantity,$location,$dateValue);
            }
            if (!$stmt->execute()) throw new RuntimeException('Save failed');
            $newId=$conn->insert_id; $stmt->close();
            if (!$editing) {
                $code='INV-'.str_pad((string)$newId,5,'0',STR_PAD_LEFT);
                $stmt=$conn->prepare('UPDATE inventory_items SET product_code=? WHERE id=?');
                $stmt->bind_param('si',$code,$newId); if (!$stmt->execute()) throw new RuntimeException('Code failed'); $stmt->close();
            }
            $conn->commit(); header('Location: inventory.php?message='.urlencode($editing?'Item updated successfully.':'Item added successfully.')); exit;
        } catch (Throwable $e) { $conn->rollback(); error_log($e->getMessage()); $errorMessage='Unable to save the item.'; }
    }
}

// Delete selected items (admin only), same flow as Staff Management.
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "delete_selected") {
    if (!$isAdmin) {
        header("Location: inventory.php?message=" . urlencode("Only admins can delete inventory items."));
        exit;
    }

    $ids = $_POST["selected_ids"] ?? [];
    if (!is_array($ids) || count($ids) === 0) {
        header("Location: inventory.php?message=" . urlencode("Please select at least one item."));
        exit;
    }

    $ids = array_values(array_unique(array_filter(
        array_map("intval", $ids),
        function ($id) { return $id > 0; }
    )));

    if (!$ids) {
        header("Location: inventory.php?message=" . urlencode("Please select valid inventory records."));
        exit;
    }

    $placeholders = implode(",", array_fill(0, count($ids), "?"));
    $types = str_repeat("i", count($ids));
    $stmt = $conn->prepare("DELETE FROM inventory_items WHERE id IN ($placeholders)");

    if (!$stmt) {
        error_log("Bulk inventory delete prepare error: " . $conn->error);
        header("Location: inventory.php?message=" . urlencode("Unable to delete selected items."));
        exit;
    }

    $stmt->bind_param($types, ...$ids);
    try { $ok = $stmt->execute(); $deleteError=$stmt->errno; }
    catch(Throwable $e){$ok=false;$deleteError=(int)$e->getCode();error_log($e->getMessage());}
    $stmt->close();
    $deleteMessage=$ok?"Selected items deleted.":($deleteError===1451?"Cannot delete linked inventory. Remove its rental links in Rental Inventory Links first.":"Unable to delete selected items.");
    header("Location: inventory.php?message=" . urlencode($deleteMessage));
    exit;
}

// Shared inventory: all items are loaded; search, sort, filter and paging happen in the browser.
$inventoryItems = [];
$listQuery = $conn->query(
    "SELECT id, product_name, category, product_code, quantity, supply_date, location, description, unit, quantity_note
     FROM inventory_items ORDER BY product_name ASC"
);
if ($listQuery) {
    while ($item = $listQuery->fetch_assoc()) $inventoryItems[] = $item;
} else {
    error_log("Inventory list query error: " . $conn->error);
}

$rentalStock=null;
try {$rentalStock=rsSnapshot($conn,$inventoryItems);}catch(Throwable $e){error_log($e->getMessage());}
foreach ($inventoryItems as $item) {
    if ($item['category'] !== '' && !in_array($item['category'],$categories,true)) $categories[]=$item['category'];
    if ($item['location'] !== '' && !in_array($item['location'],$locations,true)) $locations[]=$item['location'];
}
sort($categories); sort($locations);
$message = trim($_GET["message"] ?? "");
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>DocuBiz - Inventory</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Poppins',sans-serif}
body{background:#d8dcdb;color:#333;min-height:100vh}
.app-layout{display:flex;flex-direction:column;min-height:100vh}
.topbar{background:#122b49;min-height:60px;display:flex;align-items:center;justify-content:space-between;padding:10px 20px;color:#fff;gap:20px}
.brand-container{display:flex;align-items:center;gap:15px;min-width:180px}
.hamburger-btn,.icon-btn{background:none;border:0;color:#fff;cursor:pointer;display:flex;align-items:center}
.brand-name{font-size:1.4rem;font-weight:600}
.search-bar{position:relative;width:min(380px,35vw);display:flex;align-items:center}
.search-bar input[type=text]{width:100%;padding:8px 42px 8px 16px;border-radius:20px;border:0;outline:0;font-size:.85rem;color:#2d3748}
.search-bar input[type=text]::placeholder{color:#8fa0b5}
.search-btn{position:absolute;right:12px;background:none;border:0;color:#122b49;cursor:pointer;display:flex;align-items:center}
.topbar-actions{display:flex;align-items:center;gap:18px}
.icon-btn{padding:4px;text-decoration:none;opacity:.9}
.icon-btn:hover{opacity:1}
.user-profile{display:flex;align-items:center;gap:10px;margin-left:10px}
.profile-avatar{width:34px;height:34px;border-radius:50%;background:#2b5585;display:flex;align-items:center;justify-content:center;font-size:.85rem;font-weight:600;color:#fff}
.profile-info{display:flex;flex-direction:column;line-height:1.2}
.user-name{font-size:.82rem;font-weight:500}
.user-role{font-size:.72rem;color:#9bb3d1}
.logout-btn{color:#fff;text-decoration:none;font-size:.8rem;opacity:.9;white-space:nowrap}
.logout-btn:hover{opacity:1;text-decoration:underline}
.main-body{display:flex;flex:1}
.sidebar{width:210px;flex-shrink:0;background:#122b49;padding-top:15px;border-top:1px solid rgba(255,255,255,.08)}
.sidebar-menu{display:flex;flex-direction:column}
.menu-item{display:flex;align-items:center;gap:12px;padding:12px 20px;color:#b0c4de;text-decoration:none;font-size:.88rem;transition:all .2s ease}
.menu-item:hover{color:#fff;background:rgba(255,255,255,.05)}
.menu-item.active{color:#fff;background:#274b73}
.content-area{flex:1;min-width:0;padding:30px 40px;background:#d5dad9}
.page-header{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:20px;flex-wrap:wrap}
.page-title{font-size:1.8rem;font-weight:600;color:#2a343d}
.action-buttons{display:flex;gap:10px;flex-wrap:wrap}
.btn-action,.btn-add-items{background:#72dbd9;color:#1a365d;border:0;border-radius:18px;padding:8px 16px;font-size:.82rem;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:6px;white-space:nowrap;box-shadow:0 2px 5px rgba(0,0,0,.05)}
.btn-add-items{padding:8px 18px;font-size:.85rem}
.inventory-table-card{background:#fff;border-radius:12px;padding:15px 20px;box-shadow:0 4px 15px rgba(0,0,0,.04)}
.table-scroll{width:100%;overflow-x:auto}
.inventory-table{width:100%;border-collapse:collapse;text-align:left;min-width:720px}
.inventory-table th{font-size:.72rem;font-weight:600;color:#718096;text-transform:uppercase;padding:12px 10px;border-bottom:1px solid #edf2f7}
.inventory-table td{padding:12px 10px;font-size:.85rem;color:#2d3748;vertical-align:middle;border-bottom:1px solid #f7fafc}
.inventory-table tbody tr{transition:background-color .15s ease}
.inventory-table tbody tr:hover{background:#f1f5f9}
.row-highlight{background:#f7fafc}
.inventory-table tbody tr.row-selected,
.inventory-table tbody tr.row-selected:hover{background:#cfeeea}
.table-empty{text-align:center;padding:25px!important;color:#718096!important}
.pagination{display:flex;align-items:center;gap:8px;margin-top:20px;font-size:.85rem}
.page-link{display:flex;align-items:center;justify-content:center;min-width:26px;height:26px;padding:0 6px;border-radius:4px;text-decoration:none;color:#4a5568;font-weight:500}
.page-link.active{background:#319795;color:#fff}
.filter-area{display:none;margin-bottom:15px;align-items:center;gap:14px;flex-wrap:wrap}
.filter-area label{font-size:.82rem;margin-right:6px}
.filter-area select,.filter-area input[type=date]{padding:7px 10px;border:1px solid #cbd5e0;border-radius:8px;color:#2d3748;font-size:.82rem;background:#fff}
.filter-group{display:flex;align-items:center}
.form-btn{border:0;border-radius:18px;padding:9px 18px;font-size:.82rem;font-weight:600;cursor:pointer}
.form-btn.delete{background:#e53e3e;color:#fff}
.modal-overlay{position:fixed;inset:0;background:#122b4999;display:flex;align-items:center;justify-content:center;z-index:1000;opacity:0;visibility:hidden;transition:opacity .25s,visibility .25s;padding:15px}
.modal-overlay.active{opacity:1;visibility:visible}
.modal-container{width:100%;max-width:480px;background:#fff;border-radius:14px;overflow:visible;box-shadow:0 10px 30px #0003}
.modal-header{background:#122b49;padding:18px 24px;color:#fff;font-size:1.25rem;font-weight:600;border-radius:14px 14px 0 0}
.modal-body{padding:24px 28px}
.form-group{margin-bottom:18px}
.form-group label{display:block;font-size:.85rem;font-weight:600;color:#122b49;margin-bottom:6px}
.form-control{width:100%;padding:10px 14px;border:1px solid #cbd5e0;border-radius:10px;font-size:.85rem;color:#2d3748;background:#fff}
.quantity-counter{display:flex;align-items:center;justify-content:space-between;border:1px solid #cbd5e0;border-radius:10px;padding:6px 14px}
.qty-btn{background:none;border:0;font-size:1.2rem;color:#718096;cursor:pointer}
.qty-value{font-size:.9rem;color:#a0aec0}
.custom-dropdown{position:relative}
.dropdown-select-btn{width:100%;padding:10px 14px;border:1px solid #cbd5e0;border-radius:10px;background:#fff;display:flex;justify-content:space-between;cursor:pointer;font-size:.85rem;color:#a0aec0}
.dropdown-list{position:absolute;top:calc(100% + 4px);left:0;width:100%;background:#fff;border:1px solid #cbd5e0;border-radius:10px;box-shadow:0 4px 12px #0002;display:none;z-index:20;max-height:200px;overflow-y:auto}
.dropdown-list.active{display:block}
.dropdown-item{padding:10px 14px;font-size:.85rem;cursor:pointer}
.dropdown-item:hover{background:#f1f5f9}
.modal-footer{display:flex;justify-content:flex-end;gap:12px;margin-top:24px}
.btn-modal-cancel,.btn-modal-save{padding:8px 20px;border-radius:8px;font-size:.85rem;cursor:pointer}
.btn-modal-cancel{border:1px solid #cbd5e0;background:#fff;color:#4a5568}
.btn-modal-save{border:0;background:#72dbd9;color:#1a365d;font-weight:600}
.notice{margin-bottom:15px;font-size:.85rem}
.error{color:#c53030}
.success{color:#276749}
.notice-box{margin-bottom:15px;padding:10px 14px;border-radius:8px;background:#e6fffa;color:#234e52;font-size:.85rem}
@media(max-width:1000px){.content-area{padding:24px 20px}.sidebar{width:60px}.sidebar .menu-item span{display:none}.sidebar .menu-item{justify-content:center;padding:13px 10px}.topbar{flex-wrap:wrap}.search-bar{width:250px}}
@media(max-width:650px){.topbar{gap:12px}.brand-container{min-width:auto}.search-bar{order:3;width:100%;max-width:none}.topbar-actions{margin-left:auto}.profile-info{display:none}.content-area{padding:20px 12px}.page-title{font-size:1.5rem}.inventory-table-card{padding:12px}.action-buttons{gap:6px}}

.inventory-table{min-width:1250px}.inventory-stock-number{font-variant-numeric:tabular-nums;white-space:nowrap}.inventory-stock-shortage[hidden]{display:none}.inventory-stock-shortage{display:block;color:#a52b2b;font-size:.72rem}.rental-stock-notice{font-size:.78rem;line-height:1.6;color:#64748b;margin:0 0 14px}.rental-stock-notice.partial{color:#94651d}.rental-stock-notice.error{color:#a52b2b}.rental-stock-link{text-decoration:none}.page-link{border:0;background:transparent;cursor:pointer;min-width:32px;height:32px}.page-link:first-child,.page-link:last-child{min-width:44px;height:44px;font-size:24px}.page-link:disabled{cursor:default}.inventory-dialog{max-width:620px;max-height:90vh;overflow:auto}.inventory-fields{display:grid;grid-template-columns:1fr 1fr;gap:12px}.inventory-fields .form-group{margin:0}.inventory-confirm{max-width:420px}.inventory-confirm h2{font-size:21px;color:#202c3d;font-weight:500;margin-bottom:12px}.inventory-confirm p{font-size:13px;line-height:1.6;color:#202c3d}.inventory-confirm #confirmProceed{background:#122b49;color:#fff}#inventoryConfirm{z-index:1100}@media(max-width:550px){.inventory-fields{grid-template-columns:1fr}}
/* Product name and code share one cell, with a readable secondary line. */
.inventory-table td.inventory-product-cell{min-width:185px;line-height:1.45}
.inventory-table .inventory-product-name{display:block;font-weight:500;overflow-wrap:break-word}
.inventory-table .inventory-product-code{display:block;margin-top:2px;color:#87909b;font-size:.78rem;font-weight:400;line-height:1.4;white-space:nowrap}
.inventory-table td.inventory-supply-date{white-space:nowrap;font-variant-numeric:tabular-nums}
.sidebar { display: flex; flex-direction: column; }
    .sidebar-logout {
      margin-top: auto;
      position: sticky;
      bottom: 0;
      background-color: #122b49;
      border-top: 1px solid rgba(255, 255, 255, 0.08);
      width: 100%;
      border-left: none;
      border-right: none;
      border-bottom: none;
      cursor: pointer;
      text-align: left;
    }
    .logout-dialog {
      position: fixed;
      inset: 0;
      margin: auto;
      width: min(400px, calc(100% - 32px));
      border: none;
      border-radius: 12px;
      padding: 25px;
      color: #2d3748;
      background: #ffffff;
      box-shadow: 0 4px 15px rgba(0, 0, 0, 0.15);
    }
    .logout-dialog::backdrop { background: rgba(18, 43, 73, 0.45); }
    .logout-dialog h2 { font-size: 1rem; font-weight: 600; margin-bottom: 10px; }
    .logout-dialog p { font-size: 0.85rem; color: #718096; margin-bottom: 20px; }
    .logout-dialog .task-form-actions { justify-content: flex-end; }
    .logout-dialog .task-save-btn { text-decoration: none; }
    .logout-dialog .task-form-actions {
      display: flex;
      gap: 8px;
    }
    .logout-dialog .task-save-btn,
    .logout-dialog .task-cancel-btn {
      padding: 7px 12px;
      border: none;
      border-radius: 6px;
      cursor: pointer;
      font-size: 0.76rem;
    }
    .logout-dialog .task-save-btn {
      background: #122b49;
      color: #ffffff;
    }
    .logout-dialog .task-cancel-btn {
      background: #e2e8f0;
      color: #2d3748;
    }
</style>
<?php require __DIR__.'/appearance_head.php'; ?>
</head>
<body>
<div class="app-layout">
<header class="topbar">
  <div class="brand-container"><button class="hamburger-btn" type="button" aria-label="Menu"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button><span class="brand-name">DocuBiz</span></div>
  <div class="search-bar">
    <input type="text" id="topSearch" placeholder="Search inventory..." aria-label="Search inventory">
    <button type="button" class="search-btn" id="searchButton" aria-label="Search"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></button>
  </div>
  <div class="topbar-actions">
    <a href="settings.php" class="icon-btn" title="Settings" aria-label="Settings">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l-.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-.33-1.82A1.65 1.65 0 0 0 3 13h-.09A2 2 0 0 1 1 11a2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 7a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V1a2 2 0 0 1 2-1 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0l.06.06a2 2 0 0 1 0 2.83l-.06-.06a1.65 1.65 0 0 0-.33 1.82V8a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
    </a>
    <button data-notification-bell type="button" class="icon-btn" title="Notifications" aria-label="Notifications">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
    </button>
    <div class="user-profile">
      <div class="profile-avatar"><?= inventoryEscape($avatarText) ?></div>
      <div class="profile-info">
        <span class="user-name"><?= inventoryEscape($displayName) ?></span>
        <span class="user-role"><?= inventoryEscape($displayRole) ?></span>
      </div>
    </div>
  </div>
</header>
<div class="main-body">
<aside class="sidebar">
<nav class="sidebar-menu">
<a href="dashboard.php" class="menu-item"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Dashboard</span></a>
<a href="messages.php" class="menu-item"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg><span>Messages</span></a>
<a href="calendar.php" class="menu-item"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>Calendar</span></a>
<a href="projects.php" class="menu-item"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg><span>Projects</span></a>
<a href="inventory.php" class="menu-item active"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path></svg><span>Inventory</span></a>
<a href="documents.php" class="menu-item"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg><span>Documents</span></a>
<?php if ($isAdmin): ?>
<a href="staff_management.php" class="menu-item"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg><span>Staff Management</span></a>
<a href="finances.php" class="menu-item"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"></line><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg><span>Finances</span></a>
<?php endif; ?>
</nav>
        <button type="button" class="menu-item sidebar-logout" id="sidebarLogoutButton" aria-label="Log Out" title="Log Out" aria-haspopup="dialog">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 17l5-5-5-5"></path><path d="M15 12H3"></path><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path></svg>
          <span>Log Out</span>
        </button>
</aside>

<main class="content-area">
<div class="page-header">
  <h1 class="page-title">Inventory</h1>
  <div class="action-buttons">
    <?php if ($isAdmin): ?><a class="btn-action rental-stock-link" href="rental_inventory_mapping.php">Rental Inventory Links</a><?php endif; ?>
    <button class="btn-action" id="sortButton" type="button">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/></svg>
      Sort
    </button>
    <button class="btn-action" id="filterButton" type="button">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
      Filter
    </button>
    <button class="btn-add-items" id="openAddItemModal" type="button">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      Add Items
    </button>
  </div>
</div>

<?php if ($errorMessage !== ""): ?><p class="notice error"><?= inventoryEscape($errorMessage) ?></p><?php endif; ?>
<?php if (($_GET["success"] ?? "") === "added"): ?><p class="notice success">Item added successfully!</p><?php endif; ?>
<?php if ($message !== ""): ?><div class="notice-box"><?= inventoryEscape($message) ?></div><?php endif; ?>

<div class="inventory-table-card">
  <p id="rentalStockNotice" class="rental-stock-notice" role="status">Loading rental availability…</p>
  <noscript><p class="rental-stock-notice">Reload the page to refresh scheduled stock quantities.</p></noscript>
  <div class="filter-area" id="filterArea">
    <div class="filter-group">
      <label for="categoryFilter">Category:</label>
      <select id="categoryFilter">
        <option value="">All Categories</option>
        <?php foreach ($categories as $cat): ?><option value="<?= inventoryEscape($cat) ?>"><?= inventoryEscape($cat) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="filter-group">
      <label for="locationFilter">Location:</label>
      <select id="locationFilter">
        <option value="">All Locations</option>
        <?php foreach ($locations as $loc): ?><option value="<?= inventoryEscape($loc) ?>"><?= inventoryEscape($loc) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="filter-group">
      <label for="dateFilter">Supply History:</label>
      <select id="dateFilter">
        <option value="">All Time</option>
        <option value="today">Today</option>
        <option value="last_7_days">Last 7 days</option>
        <option value="last_30_days">Last 30 days</option>
        <option value="this_year">This year</option>
        <option value="last_year">Last year</option>
        <option value="custom">Custom date range...</option>
      </select>
    </div>
    <div class="filter-group" id="customDateGroup" style="display:none; gap:8px;">
      <label for="customFrom">From</label><input type="date" id="customFrom">
      <label for="customTo">To</label><input type="date" id="customTo">
    </div>
    <button type="button" class="btn-action" id="clearFilter">Clear Filter</button>
  </div>

  <form method="post" action="inventory.php" id="bulkDeleteForm">
    <input type="hidden" name="action" value="delete_selected"><input type="hidden" name="csrf" value="<?= inventoryEscape($csrf) ?>">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
      <span id="selectionCount" style="font-size:.8rem; color:#718096;">Select items using the checkboxes.</span>
      <?php if ($isAdmin): ?><button class="form-btn delete" type="submit" id="bulkDeleteButton" style="display:none;">Delete Selected</button><?php endif; ?>
    </div>

    <div class="table-scroll">
    <table class="inventory-table">
      <thead>
        <tr>
          <th style="width:40px;"><input type="checkbox" id="selectAll" aria-label="Select all items"></th>
          <th>Product Name</th>
          <th>Category</th>
          <th>Description</th><th>Unit</th>
          <th>Total Quantity</th><th id="stockUseHeading">In Use (Rental)</th><th id="stockAvailableHeading">Available</th>
          <th>Supply History</th>
          <th>Location</th><?php if ($isAdmin): ?><th>Actions</th><?php endif; ?>
        </tr>
      </thead>
      <tbody id="inventoryTableBody">
      <?php foreach ($inventoryItems as $item): ?>
        <tr
          data-id="<?= (int)$item["id"] ?>"
          data-name="<?= inventoryEscape($item["product_name"]) ?>"
          data-category="<?= inventoryEscape($item["category"]) ?>"
          data-code="<?= inventoryEscape($item["product_code"] ?? "") ?>"
          data-qty="<?= inventoryEscape($item["quantity"]) ?>" data-description="<?= inventoryEscape($item["description"]) ?>" data-unit="<?= inventoryEscape($item["unit"]) ?>"
          data-date="<?= inventoryEscape($item["supply_date"] ?? "") ?>"
          data-location="<?= inventoryEscape($item["location"]) ?>"
        >
          <td><input type="checkbox" class="inventory-checkbox" name="selected_ids[]" value="<?= (int)$item["id"] ?>" aria-label="Select <?= inventoryEscape($item["product_name"]) ?>"></td>
          <td class="inventory-product-cell">
            <span class="inventory-product-name"><?= inventoryEscape(strtoupper($item["product_name"])) ?></span>
            <?php if (!empty($item["product_code"])): ?>
              <span class="inventory-product-code"><?= inventoryEscape($item["product_code"]) ?></span>
            <?php endif; ?>
          </td>
          <td><?= inventoryEscape(strtoupper($item["category"])) ?></td>
          <td><?= inventoryEscape($item["description"] ?: "—") ?></td><td><?= inventoryEscape($item["unit"] ?: "—") ?></td>
          <td data-stock="total" class="inventory-stock-number"><?= $item["quantity"] === null ? inventoryEscape($item["quantity_note"] === "Blank" || !$item["quantity_note"] ? "Unconfirmed" : $item["quantity_note"]) : inventoryEscape($item["quantity"]) ?></td>
          <?php $rs=$rentalStock['stock'][(int)$item['id']]??null; ?>
          <td class="inventory-stock-number" data-stock="in_use"><?= $rs===null?'—':(int)$rs['in_use'] ?></td>
          <td class="inventory-stock-number" data-stock="available"><span><?= $rs===null||$rs['available']===null?'—':(int)$rs['available'] ?></span><small class="inventory-stock-shortage" <?= empty($rs['shortage'])?'hidden':'' ?>><?= !empty($rs['shortage'])?'Short by '.(int)$rs['shortage']:'' ?></small></td>
          <td class="inventory-supply-date"><?= !empty($item["supply_date"]) ? inventoryEscape(date("Y-m-d H:i:s", strtotime($item["supply_date"]))) : "—" ?></td>
          <td><?= inventoryEscape($item["location"] ?: "—") ?></td><?php if ($isAdmin): ?><td><button type="button" class="btn-action edit-inventory">Edit</button></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </form>

  <div class="pagination" id="pagination"></div>
</div>
</main></div></div>

<div class="modal-overlay" id="addItemModal"><div class="modal-container inventory-dialog" role="dialog" aria-modal="true" aria-labelledby="inventoryTitle"><div class="modal-header" id="inventoryTitle">Add Item</div><div class="modal-body"><form method="post" id="addItemForm">
<input type="hidden" name="csrf" value="<?= inventoryEscape($csrf) ?>"><input type="hidden" name="action" value="add_item"><input type="hidden" name="id">
<div class="inventory-fields">
<?php foreach (['product_name'=>['Product Name',150],'category'=>['Category',100],'description'=>['Description',255],'unit'=>['Unit',30],'location'=>['Location',100]] as $key=>$field): ?>
<div class="form-group"><label for="inv_<?= $key ?>"><?= $field[0] ?></label><input class="form-control" id="inv_<?= $key ?>" name="<?= $key ?>" maxlength="<?= $field[1] ?>" <?= in_array($key,['product_name','category'])?'required':'' ?> <?= $key==='category'?'list="inventoryCategories"':($key==='location'?'list="inventoryLocations"':'') ?>></div>
<?php endforeach; ?>
<div class="form-group"><label for="inv_quantity">Total Quantity</label><input type="number" class="form-control" id="inv_quantity" name="quantity" min="0" max="2147483647" step="1" placeholder="Unknown if blank"></div>
<div class="form-group"><label for="inv_supply_date">Supply date</label><input type="date" class="form-control" id="inv_supply_date" name="supply_date"></div>
</div><datalist id="inventoryCategories"><?php foreach($categories as $cat): ?><option value="<?= inventoryEscape($cat) ?>"><?php endforeach; ?></datalist><datalist id="inventoryLocations"><?php foreach($locations as $loc): ?><option value="<?= inventoryEscape($loc) ?>"><?php endforeach; ?></datalist>
<div class="modal-footer"><button type="button" class="btn-modal-cancel" id="closeAddItemModal">Cancel</button><button type="submit" class="btn-modal-save">Save Item</button></div></form></div></div></div>
<div class="modal-overlay" id="inventoryConfirm"><div class="modal-container inventory-confirm" role="alertdialog" aria-modal="true" aria-labelledby="confirmTitle"><div class="modal-body"><h2 id="confirmTitle"></h2><p id="confirmMessage"></p><div class="modal-footer"><button type="button" class="btn-modal-cancel" id="confirmCancel">Cancel</button><button type="button" class="btn-modal-save" id="confirmProceed">Confirm</button></div></div></div></div>

<script>
/* ---------- Table: search, sort, filter, pagination, selection ---------- */
const searchInput = document.getElementById("topSearch");
const tableBody = document.getElementById("inventoryTableBody");
const allRows = Array.from(tableBody.querySelectorAll("tr"));
const pagination = document.getElementById("pagination");
const selectAll = document.getElementById("selectAll");
const selectionCount = document.getElementById("selectionCount");
const bulkDeleteButton = document.getElementById("bulkDeleteButton"); // only exists for admins
const bulkDeleteForm = document.getElementById("bulkDeleteForm");
const filterArea = document.getElementById("filterArea");
const categoryFilter = document.getElementById("categoryFilter");
const locationFilter = document.getElementById("locationFilter");
const dateFilter = document.getElementById("dateFilter");
const customDateGroup = document.getElementById("customDateGroup");
const customFrom = document.getElementById("customFrom");
const customTo = document.getElementById("customTo");

let sortAscending = true;   // rows arrive from the server sorted A-Z by product name
let currentPage = 1;
const rowsPerPage = 50;
let visibleRows = [...allRows];

function getRowData(row) {
    return {
        id: row.dataset.id || "",
        name: row.dataset.name || "",
        category: row.dataset.category || "",
        code: row.dataset.code || "",
        qty: row.dataset.qty || "",
        date: row.dataset.date || "",
        location: row.dataset.location || ""
    };
}

function formatDate(d) {
    const m = String(d.getMonth() + 1).padStart(2, "0");
    const day = String(d.getDate()).padStart(2, "0");
    return d.getFullYear() + "-" + m + "-" + day;
}

function matchesDate(dateStr) {
    const mode = dateFilter.value;
    if (!mode) return true;
    if (!dateStr) return false;

    const now = new Date();
    const today = formatDate(now);

    if (mode === "today") return dateStr === today;

    if (mode === "last_7_days" || mode === "last_30_days") {
        const days = mode === "last_7_days" ? 7 : 30;
        const start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - days);
        return dateStr >= formatDate(start);
    }

    if (mode === "this_year") return dateStr.startsWith(String(now.getFullYear()));
    if (mode === "last_year") return dateStr.startsWith(String(now.getFullYear() - 1));

    if (mode === "custom") {
        const from = customFrom.value, to = customTo.value;
        if (!from || !to || from > to) return true; // ignore until a valid range is chosen
        return dateStr >= from && dateStr <= to;
    }
    return true;
}

function applySort() {
    visibleRows.sort((a, b) => {
        const comparison = a.dataset.name.localeCompare(b.dataset.name);
        return sortAscending ? comparison : -comparison;
    });
}

function updateTable() {
    const query = searchInput.value.trim().toLowerCase();

    visibleRows = allRows.filter(row => {
        const data = getRowData(row);
        const searchable = [data.name, data.category, data.code, data.location, row.dataset.description, row.dataset.unit]
            .join(" ").toLowerCase();

        return searchable.includes(query) &&
            (!categoryFilter.value || data.category === categoryFilter.value) &&
            (!locationFilter.value || data.location === locationFilter.value) &&
            matchesDate(data.date);
    });

    applySort();
    currentPage = 1;
    renderPage();
}

function renderPage() {
    const pageCount = Math.max(1, Math.ceil(visibleRows.length / rowsPerPage));
    if (currentPage > pageCount) currentPage = pageCount;

    allRows.forEach(row => {
        row.style.display = "none";
    });

    const start = (currentPage - 1) * rowsPerPage;
    const pageRows = visibleRows.slice(start, start + rowsPerPage);

    pageRows.forEach((row, index) => {
        row.style.display = "";
        row.classList.toggle("row-highlight", index % 2 === 1);
        tableBody.appendChild(row);
    });

    if (visibleRows.length === 0) {
        let emptyRow = document.getElementById("emptyInventoryRow");
        if (!emptyRow) {
            emptyRow = document.createElement("tr");
            emptyRow.id = "emptyInventoryRow";
            const text = allRows.length === 0
                ? "No inventory items yet. Click Add Items to add your first product."
                : "No inventory items match your search or filter.";
            emptyRow.innerHTML = '<td colspan="<?= $isAdmin ? 11 : 10 ?>" class="table-empty">' + text + '</td>';
        }
        tableBody.appendChild(emptyRow);
    } else {
        const emptyRow = document.getElementById("emptyInventoryRow");
        if (emptyRow) emptyRow.remove();
    }

    pagination.innerHTML = "";

    function addPageLink(label, page, active, disabled) {
        const link = document.createElement("button");
        link.type = "button";
        link.className = "page-link" + (active ? " active" : "");
        link.textContent = label;

        if (disabled) {
            link.disabled = true; link.style.opacity = ".4";
            link.style.pointerEvents = "none";
        }

        link.addEventListener("click", event => {
            event.preventDefault();
            if (!disabled) {
                currentPage = page;
                renderPage();
            }
        });

        pagination.appendChild(link);
    }

    addPageLink("‹", currentPage - 1, false, currentPage === 1);
    for (let page = 1; page <= pageCount; page++) {
        addPageLink(String(page), page, page === currentPage, false);
    }
    addPageLink("›", currentPage + 1, false, currentPage === pageCount);

    updateSelectionDisplay();
}

function updateSelectionDisplay() {
    const checked = tableBody.querySelectorAll(".inventory-checkbox:checked");
    selectionCount.textContent = checked.length
        ? checked.length + " item(s) selected."
        : "Select items using the checkboxes.";

    if (bulkDeleteButton) {
        bulkDeleteButton.style.display = checked.length ? "inline-block" : "none";
    }

    const pageRows = visibleRows.slice((currentPage-1)*rowsPerPage,currentPage*rowsPerPage);
    selectAll.checked = pageRows.length > 0 && pageRows.every(row => row.querySelector(".inventory-checkbox").checked);

    selectAll.indeterminate = pageRows.some(row=>row.querySelector(".inventory-checkbox").checked) && !selectAll.checked;

    allRows.forEach(row => {
        const checkbox = row.querySelector(".inventory-checkbox");
        row.classList.toggle("row-selected", !!checkbox && checkbox.checked);
    });
}

searchInput.addEventListener("input", updateTable);
document.getElementById("searchButton").addEventListener("click", updateTable);

document.getElementById("sortButton").addEventListener("click", () => {
    sortAscending = !sortAscending;
    applySort();
    currentPage = 1;
    renderPage();
});

document.getElementById("filterButton").addEventListener("click", () => {
    filterArea.style.display = filterArea.style.display === "flex" ? "none" : "flex";
});

categoryFilter.addEventListener("change", updateTable);
locationFilter.addEventListener("change", updateTable);
dateFilter.addEventListener("change", () => {
    customDateGroup.style.display = dateFilter.value === "custom" ? "flex" : "none";
    updateTable();
});
customFrom.addEventListener("change", updateTable);
customTo.addEventListener("change", updateTable);

document.getElementById("clearFilter").addEventListener("click", () => {
    categoryFilter.value = "";
    locationFilter.value = "";
    dateFilter.value = "";
    customFrom.value = "";
    customTo.value = "";
    customDateGroup.style.display = "none";
    searchInput.value = "";
    updateTable();
});

selectAll.addEventListener("change", () => {
    visibleRows.slice((currentPage-1)*rowsPerPage,currentPage*rowsPerPage).forEach(row => {
        row.querySelector(".inventory-checkbox").checked = selectAll.checked;
    });
    updateSelectionDisplay();
});

tableBody.addEventListener("change", event => {
    if (event.target.classList.contains("inventory-checkbox")) {
        updateSelectionDisplay();
    }
});

const modal=document.getElementById('addItemModal'), form=document.getElementById('addItemForm'), confirmModal=document.getElementById('inventoryConfirm');
let pending=null, previousFocus=null;
function confirmAction(title,message,button,callback){
 previousFocus=document.activeElement; pending=callback;
 document.getElementById('confirmTitle').textContent=title; document.getElementById('confirmMessage').textContent=message; document.getElementById('confirmProceed').textContent=button;
 confirmModal.classList.add('active'); document.getElementById('confirmCancel').focus();
}
function closeConfirm(){confirmModal.classList.remove('active');pending=null; if(previousFocus)previousFocus.focus();}
document.getElementById('confirmCancel').onclick=closeConfirm;
document.getElementById('confirmProceed').onclick=()=>{const callback=pending;closeConfirm();if(callback)callback();};
confirmModal.addEventListener('click',e=>{if(e.target===confirmModal)closeConfirm();});
bulkDeleteForm.addEventListener('submit',e=>{e.preventDefault(); const n=tableBody.querySelectorAll('.inventory-checkbox:checked').length;if(n)confirmAction('Delete inventory items?',`Permanently delete ${n} selected item(s)? This action cannot be undone.`,'Delete',()=>HTMLFormElement.prototype.submit.call(bulkDeleteForm));});
form.addEventListener('submit',e=>{if(form.elements.action.value!=='edit_item')return;e.preventDefault();confirmAction('Save changes?','Are you sure you want to update this inventory item?','Save Changes',()=>{if(form.reportValidity())HTMLFormElement.prototype.submit.call(form);});});
function openEditor(row){form.reset();form.elements.action.value=row?'edit_item':'add_item';form.elements.id.value=row?row.dataset.id:'';
 document.getElementById('inventoryTitle').textContent=row?'Edit Item':'Add Item';
 const map={product_name:'name',category:'category',description:'description',unit:'unit',quantity:'qty',location:'location',supply_date:'date'};
 Object.entries(map).forEach(([field,key])=>form.elements[field].value=row?(row.dataset[key]||''):(field==='quantity'?'0':field==='supply_date'?formatDate(new Date()):''));
 modal.classList.add('active');form.elements.product_name.focus();
}
document.getElementById('openAddItemModal').onclick=()=>openEditor(null);
tableBody.addEventListener('click',e=>{const edit=e.target.closest('.edit-inventory');if(edit)openEditor(edit.closest('tr'));});
function discard(){confirmAction('Discard changes?','All unsaved changes will be lost. Are you sure you want to discard them?','Discard',()=>{modal.classList.remove('active');form.reset();});}
document.getElementById('closeAddItemModal').onclick=discard;
modal.addEventListener('click',e=>{if(e.target===modal)discard();});
document.addEventListener('keydown',e=>{if(e.key==='Escape'){if(confirmModal.classList.contains('active'))closeConfirm();else if(modal.classList.contains('active'))discard();}});

updateTable();
/* Refresh on opening/returning to this tab, then every 30 seconds while visible. */
const stockNotice=document.getElementById('rentalStockNotice');
function showStock(snapshot){
    if(!snapshot||!snapshot.stock){
        stockNotice.className='rental-stock-notice error';stockNotice.textContent='Rental availability unavailable. Check the rental stock migration or reload.';
        for(const row of allRows){row.querySelector('[data-stock="in_use"]').textContent='—';row.querySelector('[data-stock="available"] span').textContent='—';row.querySelector('.inventory-stock-shortage').hidden=true;}
        return;
    }
    document.getElementById('stockUseHeading').textContent=snapshot.partial?'In Use (Known)':'In Use (Rental)';
    document.getElementById('stockAvailableHeading').textContent=snapshot.partial?'Available (Estimated)':'Available';
    stockNotice.className='rental-stock-notice'+(snapshot.partial?' partial':'');
    const missing=Object.entries(snapshot.unmapped||{}).map(([name,qty])=>`${name} (${qty})`);
    stockNotice.textContent=`Scheduled stock as of ${snapshot.as_of} (Philippine time) · ${snapshot.active} active rental agreement(s). `+(snapshot.partial?'Partial figures — unmapped or invalid rental lines may change availability. '+(missing.length?'Unlinked: '+missing.join(', ')+'. ':'')+((snapshot.invalid||[]).length?'Review rental agreements with incomplete data. ':''):'Availability is based on scheduled pickup/delivery and return times. ')+(snapshot.partial?'Ask an admin to review rental inventory links.':'');
    for(const row of allRows){
        const v=snapshot.stock[row.dataset.id],use=row.querySelector('[data-stock="in_use"]'),cell=row.querySelector('[data-stock="available"]'),available=cell.querySelector('span'),short=cell.querySelector('small');
        // If the total changed elsewhere, refresh only the stock cells; keep the original row/selection intact.
        const totalCell=row.querySelector('[data-stock="total"]');
        if(v&&String(v.total??'')!==row.dataset.qty){row.dataset.qty=String(v.total??'');totalCell.textContent=v.total??'Unconfirmed';}
        use.textContent=v?v.in_use:'—'; available.textContent=v&&v.available!==null?v.available:'—';short.hidden=!v||!v.shortage;short.textContent=v&&v.shortage?'Short by '+v.shortage:'';
        if(!v){use.textContent='—';available.textContent='—';}
    }
}
showStock(<?= json_encode($rentalStock,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?>);
let stockBusy=false;
async function refreshStock(){if(stockBusy||document.hidden)return;stockBusy=true;try{const response=await fetch('inventory.php?stock=1',{cache:'no-store',credentials:'same-origin'});if(!response.ok)throw new Error('Stock request failed');showStock(await response.json());}catch(e){showStock(null);}finally{stockBusy=false;}}
setInterval(refreshStock,30000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refreshStock();});
</script>
  <dialog class="logout-dialog" id="logoutDialog" aria-labelledby="logoutDialogTitle" aria-describedby="logoutDialogDescription">
    <h2 id="logoutDialogTitle">Log Out?</h2>
    <p id="logoutDialogDescription">Are you sure you want to log out of DocuBiz?</p>
    <div class="task-form-actions">
      <button type="button" class="task-cancel-btn" id="stayLoggedInButton" autofocus>Stay</button>
      <a href="logout.php" class="task-save-btn">Log Out</a>
    </div>
  </dialog>
  <script>
    (() => {
      const dialog = document.getElementById('logoutDialog');
      const trigger = document.getElementById('sidebarLogoutButton');
      trigger.addEventListener('click', () => dialog.showModal());
      document.getElementById('stayLoggedInButton').addEventListener('click', () => dialog.close());
      dialog.addEventListener('close', () => trigger.focus());
      dialog.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') event.stopPropagation();
      });
      dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
          const rect = dialog.getBoundingClientRect();
          if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
        }
      });
    })();
  </script>
<?php require __DIR__.'/notification_panel.php'; ?>
</body></html>