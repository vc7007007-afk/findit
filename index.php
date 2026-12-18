<?php
session_start();

/* =========================================================
   1. CONFIG, MYSQL CONNECTION & AUTO SETUP
   ========================================================= */
$DB_HOST = 'localhost';
$DB_USER = 'root';
$DB_PASS = '';
$DB_NAME = 'findit_db';

// Change these before deploying publicly
$ADMIN_NAME  = 'Administrator';
$ADMIN_EMAIL = 'admin@findit.demo';
$ADMIN_PASS  = 'FindIt@123';

$UPLOAD_DIR = __DIR__ . '/uploads';
$UPLOAD_URL = 'uploads';
if (!is_dir($UPLOAD_DIR)) {
    @mkdir($UPLOAD_DIR, 0775, true);
}

$conn = @new mysqli($DB_HOST, $DB_USER, $DB_PASS);
$dbReady = false;

if ($conn && !$conn->connect_error) {
    $conn->query("CREATE DATABASE IF NOT EXISTS `$DB_NAME` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $conn->select_db($DB_NAME);
    $conn->set_charset('utf8mb4');

    $conn->query("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        contact VARCHAR(100) DEFAULT '',
        email VARCHAR(120) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role ENUM('user','admin') DEFAULT 'user',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        owner_name VARCHAR(100) NOT NULL,
        type ENUM('Lost','Found') NOT NULL,
        name VARCHAR(150) NOT NULL,
        category VARCHAR(60) NOT NULL,
        brand VARCHAR(80) DEFAULT '',
        color VARCHAR(60) NOT NULL,
        item_date DATE NOT NULL,
        item_time VARCHAR(20) DEFAULT '',
        location VARCHAR(200) NOT NULL,
        description TEXT NOT NULL,
        secret_clue TEXT DEFAULT NULL,
        image MEDIUMTEXT DEFAULT NULL,
        status ENUM('Active','Recovered') DEFAULT 'Active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS claims (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NOT NULL,
        user_id INT NOT NULL,
        claimant_name VARCHAR(100) NOT NULL,
        claimant_email VARCHAR(120) NOT NULL,
        proof TEXT NOT NULL,
        status ENUM('Pending','Approved','Rejected') DEFAULT 'Pending',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NOT NULL,
        sender_id INT NOT NULL,
        sender_name VARCHAR(100) NOT NULL,
        sender_role VARCHAR(20) NOT NULL,
        body TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    // Seed Admin & Demo User if users table is empty
    $uCount = $conn->query("SELECT COUNT(*) AS c FROM users")->fetch_assoc()['c'] ?? 0;
    if ((int)$uCount === 0) {
        $adminHash = password_hash($ADMIN_PASS, PASSWORD_DEFAULT);
        $userHash  = password_hash('1234', PASSWORD_DEFAULT);
        $stmtU = $conn->prepare("INSERT INTO users (name, contact, email, password_hash, role) VALUES
            (?, 'Admin Desk', ?, ?, 'admin'),
            ('Aarav Sharma', '+91 98000 00000', 'member@findit.demo', ?, 'user')");
        $stmtU->bind_param('ssss', $ADMIN_NAME, $ADMIN_EMAIL, $adminHash, $userHash);
        $stmtU->execute();
    }

    // Seed sample items if items table is empty
    $iCount = $conn->query("SELECT COUNT(*) AS c FROM items")->fetch_assoc()['c'] ?? 0;
    if ((int)$iCount === 0) {
        $conn->query("INSERT INTO items (user_id, owner_name, type, name, category, brand, color, item_date, item_time, location, description, secret_clue, image, status) VALUES
            (2, 'Aarav Sharma', 'Lost', 'Black Leather Wallet', 'Wallet', 'Woodland', 'Black', '2026-12-12', '14:30', 'Central Library, 1st Floor', 'Slim black leather wallet misplaced near reading table with ID and pass.', 'Small photo inside front slot', '', 'Active'),
            (2, 'Neha Verma', 'Found', 'Black Leather Wallet', 'Wallet', 'Woodland', 'Black', '2026-12-13', '16:10', 'Central Library Lobby', 'Found a black leather wallet near library exit and kept it safe.', 'Has a card slot on left', '', 'Active'),
            (2, 'Kabir Nair', 'Found', 'Blue Insulated Water Bottle', 'Other', 'Milton', 'Blue', '2026-12-14', '11:15', 'Main Canteen Area', 'Navy blue steel bottle found on corner table after lunch.', 'Initial K on base', '', 'Active')");
    }

    $dbReady = true;
}

function send_json($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function save_upload_data_url($dataUrl, $uploadDir, $uploadUrl) {
    if (!$dataUrl) return '';
    if (preg_match('/^https?:\/\//i', $dataUrl)) {
        return $dataUrl;
    }
    if (!preg_match('/^data:image\/(png|jpe?g|webp|gif);base64,(.+)$/i', $dataUrl, $m)) {
        return '';
    }
    $ext = strtolower($m[1]);
    if ($ext === 'jpeg') $ext = 'jpg';
    $raw = base64_decode($m[2], true);
    if ($raw === false || strlen($raw) > 2 * 1024 * 1024) {
        return '';
    }
    if (is_dir($uploadDir) && is_writable($uploadDir)) {
        $fname = 'item_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $fullPath = $uploadDir . '/' . $fname;
        if (@file_put_contents($fullPath, $raw) !== false) {
            return $uploadUrl . '/' . $fname;
        }
    }
    // Fallback if uploads folder is not writable
    return $dataUrl;
}

/* =========================================================
   2. BACKEND API HANDLER
   ========================================================= */
if (isset($_GET['api'])) {
    if (!$dbReady) {
        send_json(['ok' => false, 'message' => 'Service temporarily unavailable. Please try again.'], 500);
    }

    $api = $_GET['api'];
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $u = $_SESSION['user'] ?? null;

    if ($api === 'state') {
        // Refresh session user data if logged in
        if ($u) {
            $uStmt = $conn->prepare("SELECT id, name, email, contact, role FROM users WHERE id = ?");
            $uStmt->bind_param('i', $u['id']);
            $uStmt->execute();
            $freshU = $uStmt->get_result()->fetch_assoc();
            if ($freshU) {
                $u = [
                    'id' => (int)$freshU['id'],
                    'name' => $freshU['name'],
                    'email' => $freshU['email'],
                    'contact' => $freshU['contact'],
                    'role' => $freshU['role']
                ];
                $_SESSION['user'] = $u;
            }
        }

        $items = [];
        $res = $conn->query("SELECT id, user_id AS userId, owner_name AS owner, type, name, category, brand, color,
                                    item_date AS date, item_time AS time, location, description, secret_clue AS secretClue,
                                    image, status, created_at AS created
                             FROM items ORDER BY id DESC");
        while ($r = $res->fetch_assoc()) {
            $r['id'] = (int)$r['id'];
            $r['userId'] = (int)$r['userId'];
            if (!$u || ($u['role'] !== 'admin' && (int)$r['userId'] !== (int)$u['id'])) {
                $r['secretClue'] = '';
            }
            $items[] = $r;
        }

        $claims = [];
        $cRes = $conn->query("SELECT id, item_id AS itemId, user_id AS userId, claimant_name AS name,
                                     claimant_email AS email, proof, status, created_at AS created
                              FROM claims ORDER BY id DESC");
        while ($c = $cRes->fetch_assoc()) {
            $c['id'] = (int)$c['id'];
            $c['itemId'] = (int)$c['itemId'];
            $c['userId'] = (int)$c['userId'];
            if ($u) {
                $itemOwnerCheck = $conn->query("SELECT user_id FROM items WHERE id = " . (int)$c['itemId'])->fetch_assoc();
                $isItemOwner = $itemOwnerCheck && ((int)$itemOwnerCheck['user_id'] === (int)$u['id']);
                if ($u['role'] === 'admin' || (int)$c['userId'] === (int)$u['id'] || $isItemOwner) {
                    $claims[] = $c;
                }
            }
        }

        $messages = [];
        if ($u) {
            $mRes = $conn->query("SELECT id, item_id AS itemId, sender_id AS senderId, sender_name AS senderName,
                                         sender_role AS senderRole, body, created_at AS created
                                  FROM messages ORDER BY id ASC");
            while ($m = $mRes->fetch_assoc()) {
                $m['id'] = (int)$m['id'];
                $m['itemId'] = (int)$m['itemId'];
                $m['senderId'] = (int)$m['senderId'];
                $itemRow = $conn->query("SELECT user_id FROM items WHERE id = " . (int)$m['itemId'])->fetch_assoc();
                $isOwner = $itemRow && ((int)$itemRow['user_id'] === (int)$u['id']);
                $hasClaim = $conn->query("SELECT id FROM claims WHERE item_id = " . (int)$m['itemId'] . " AND user_id = " . (int)$u['id'])->num_rows > 0;
                if ($u['role'] === 'admin' || $isOwner || $hasClaim || (int)$m['senderId'] === (int)$u['id']) {
                    $messages[] = $m;
                }
            }
        }

        $users = [];
        if ($u && $u['role'] === 'admin') {
            $uRes = $conn->query("SELECT id, name, email, contact, role FROM users ORDER BY id DESC");
            while ($ur = $uRes->fetch_assoc()) $users[] = $ur;
        }

        send_json([
            'ok' => true,
            'user' => $u,
            'items' => $items,
            'claims' => $claims,
            'messages' => $messages,
            'users' => $users
        ]);
    }

    if ($api === 'register') {
        $name     = trim($input['name'] ?? '');
        $contact  = trim($input['contact'] ?? '');
        $email    = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';

        if (!$name || !$email || strlen($password) < 4) {
            send_json(['ok' => false, 'message' => 'Please enter your name, valid email, and a password (min 4 characters).'], 400);
        }

        $chk = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $chk->bind_param('s', $email);
        $chk->execute();
        if ($chk->get_result()->num_rows > 0) {
            send_json(['ok' => false, 'message' => 'This email is already registered. Please login instead.'], 409);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $role = 'user';
        $stmt = $conn->prepare("INSERT INTO users (name, contact, email, password_hash, role) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param('sssss', $name, $contact, $email, $hash, $role);
        $stmt->execute();

        $_SESSION['user'] = ['id' => (int)$stmt->insert_id, 'name' => $name, 'email' => $email, 'contact' => $contact, 'role' => $role];
        send_json(['ok' => true, 'message' => 'Welcome to FindIt, ' . $name . '!', 'user' => $_SESSION['user']]);
    }

    if ($api === 'login') {
        $email    = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';

        $stmt = $conn->prepare("SELECT id, name, email, contact, password_hash, role FROM users WHERE email = ?");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();

        if (!$row || !password_verify($password, $row['password_hash'])) {
            send_json(['ok' => false, 'message' => 'Incorrect email or password.'], 401);
        }

        $_SESSION['user'] = [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'contact' => $row['contact'],
            'role' => $row['role']
        ];
        send_json(['ok' => true, 'message' => 'Welcome back, ' . $row['name'] . '!', 'user' => $_SESSION['user']]);
    }

    if ($api === 'logout') {
        session_unset();
        session_destroy();
        send_json(['ok' => true, 'message' => 'You have been logged out.']);
    }

    if (!$u) {
        send_json(['ok' => false, 'message' => 'Please sign in to continue.'], 401);
    }

    if ($api === 'update_profile') {
        $name = trim($input['name'] ?? '');
        $contact = trim($input['contact'] ?? '');
        if (!$name) send_json(['ok' => false, 'message' => 'Name cannot be empty.'], 400);

        $stmt = $conn->prepare("UPDATE users SET name = ?, contact = ? WHERE id = ?");
        $stmt->bind_param('ssi', $name, $contact, $u['id']);
        $stmt->execute();

        $updItems = $conn->prepare("UPDATE items SET owner_name = ? WHERE user_id = ?");
        $updItems->bind_param('si', $name, $u['id']);
        $updItems->execute();

        $_SESSION['user']['name'] = $name;
        $_SESSION['user']['contact'] = $contact;
        send_json(['ok' => true, 'message' => 'Profile updated successfully!']);
    }

    if ($api === 'create_item') {
        $type        = ($input['type'] ?? 'Lost') === 'Found' ? 'Found' : 'Lost';
        $name        = trim($input['name'] ?? '');
        $category    = trim($input['category'] ?? '');
        $brand       = trim($input['brand'] ?? '');
        $color       = trim($input['color'] ?? '');
        $date        = trim($input['date'] ?? date('Y-m-d'));
        $time        = trim($input['time'] ?? '');
        $location    = trim($input['location'] ?? '');
        $description = trim($input['description'] ?? '');
        $secretClue  = trim($input['secretClue'] ?? '');
        $image       = save_upload_data_url(trim($input['image'] ?? ''), $UPLOAD_DIR, $UPLOAD_URL);

        if (!$name || !$category || !$color || !$location || !$description) {
            send_json(['ok' => false, 'message' => 'Please fill in all required fields.'], 400);
        }

        $stmt = $conn->prepare("INSERT INTO items
            (user_id, owner_name, type, name, category, brand, color, item_date, item_time, location, description, secret_clue, image, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active')");
        $stmt->bind_param('issssssssssss', $u['id'], $u['name'], $type, $name, $category, $brand, $color, $date, $time, $location, $description, $secretClue, $image);
        $stmt->execute();

        send_json(['ok' => true, 'message' => 'Your ' . strtolower($type) . ' item report is now live!']);
    }

    if ($api === 'update_item') {
        $id          = (int)($input['id'] ?? 0);
        $name        = trim($input['name'] ?? '');
        $category    = trim($input['category'] ?? '');
        $brand       = trim($input['brand'] ?? '');
        $color       = trim($input['color'] ?? '');
        $location    = trim($input['location'] ?? '');
        $description = trim($input['description'] ?? '');
        $secretClue  = trim($input['secretClue'] ?? '');

        if ($id <= 0 || !$name || !$category || !$color || !$location || !$description) {
            send_json(['ok' => false, 'message' => 'Please fill all required fields.'], 400);
        }

        $chk = $conn->query("SELECT user_id FROM items WHERE id = $id")->fetch_assoc();
        if (!$chk) send_json(['ok' => false, 'message' => 'Item not found.'], 404);
        if ((int)$chk['user_id'] !== (int)$u['id'] && $u['role'] !== 'admin') {
            send_json(['ok' => false, 'message' => 'You can only edit your own report.'], 403);
        }

        $stmt = $conn->prepare("UPDATE items SET name = ?, category = ?, brand = ?, color = ?, location = ?, description = ?, secret_clue = ? WHERE id = ?");
        $stmt->bind_param('sssssssi', $name, $category, $brand, $color, $location, $description, $secretClue, $id);
        $stmt->execute();
        send_json(['ok' => true, 'message' => 'Report updated!']);
    }

    if ($api === 'recover_item') {
        $id = (int)($input['id'] ?? 0);
        if ($u['role'] === 'admin') {
            $stmt = $conn->prepare("UPDATE items SET status = 'Recovered' WHERE id = ?");
            $stmt->bind_param('i', $id);
        } else {
            $stmt = $conn->prepare("UPDATE items SET status = 'Recovered' WHERE id = ? AND user_id = ?");
            $stmt->bind_param('ii', $id, $u['id']);
        }
        $stmt->execute();
        send_json(['ok' => true, 'message' => 'Item marked as recovered!']);
    }

    if ($api === 'delete_item') {
        $id = (int)($input['id'] ?? 0);
        $chk = $conn->query("SELECT user_id, image FROM items WHERE id = $id")->fetch_assoc();
        if (!$chk) send_json(['ok' => false, 'message' => 'Report not found.'], 404);
        if ((int)$chk['user_id'] !== (int)$u['id'] && $u['role'] !== 'admin') {
            send_json(['ok' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if (!empty($chk['image']) && str_starts_with($chk['image'], $UPLOAD_URL . '/')) {
            $fileToDel = __DIR__ . '/' . $chk['image'];
            if (is_file($fileToDel)) @unlink($fileToDel);
        }
        $conn->query("DELETE FROM claims WHERE item_id = $id");
        $conn->query("DELETE FROM messages WHERE item_id = $id");
        $conn->query("DELETE FROM items WHERE id = $id");
        send_json(['ok' => true, 'message' => 'Report deleted.']);
    }

    if ($api === 'create_claim') {
        $itemId = (int)($input['itemId'] ?? 0);
        $proof  = trim($input['proof'] ?? '');
        if ($itemId <= 0 || !$proof) send_json(['ok' => false, 'message' => 'Please share proof of ownership.'], 400);

        $itRes = $conn->query("SELECT id, user_id FROM items WHERE id = $itemId");
        $item = $itRes ? $itRes->fetch_assoc() : null;
        if (!$item) send_json(['ok' => false, 'message' => 'Item not found.'], 404);
        if ((int)$item['user_id'] === (int)$u['id']) send_json(['ok' => false, 'message' => 'You cannot claim your own report.'], 400);

        $dup = $conn->query("SELECT id FROM claims WHERE item_id = $itemId AND user_id = " . (int)$u['id']);
        if ($dup && $dup->num_rows > 0) send_json(['ok' => false, 'message' => 'You already submitted a claim for this item.'], 409);

        $stmt = $conn->prepare("INSERT INTO claims (item_id, user_id, claimant_name, claimant_email, proof, status) VALUES (?, ?, ?, ?, ?, 'Pending')");
        $stmt->bind_param('iisss', $itemId, $u['id'], $u['name'], $u['email'], $proof);
        $stmt->execute();

        // Also seed initial message in thread
        $msgBody = "Claim submitted: " . $proof;
        $mStmt = $conn->prepare("INSERT INTO messages (item_id, sender_id, sender_name, sender_role, body) VALUES (?, ?, ?, ?, ?)");
        $mStmt->bind_param('iisss', $itemId, $u['id'], $u['name'], $u['role'], $msgBody);
        $mStmt->execute();

        send_json(['ok' => true, 'message' => 'Claim submitted! You can also message in the item thread.']);
    }

    if ($api === 'send_message') {
        $itemId = (int)($input['itemId'] ?? 0);
        $body   = trim($input['body'] ?? '');
        if ($itemId <= 0 || !$body) send_json(['ok' => false, 'message' => 'Please type a message.'], 400);

        $itemRow = $conn->query("SELECT id, user_id FROM items WHERE id = $itemId")->fetch_assoc();
        if (!$itemRow) send_json(['ok' => false, 'message' => 'Item not found.'], 404);

        $isOwner = ((int)$itemRow['user_id'] === (int)$u['id']);
        $hasClaim = $conn->query("SELECT id FROM claims WHERE item_id = $itemId AND user_id = " . (int)$u['id'])->num_rows > 0;
        if ($u['role'] !== 'admin' && !$isOwner && !$hasClaim) {
            send_json(['ok' => false, 'message' => 'Submit a claim first to start messaging on this item.'], 403);
        }

        $stmt = $conn->prepare("INSERT INTO messages (item_id, sender_id, sender_name, sender_role, body) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param('iisss', $itemId, $u['id'], $u['name'], $u['role'], $body);
        $stmt->execute();

        send_json(['ok' => true, 'message' => 'Message sent.']);
    }

    if ($api === 'update_claim') {
        if ($u['role'] !== 'admin') send_json(['ok' => false, 'message' => 'Unauthorized action.'], 403);
        $claimId = (int)($input['id'] ?? 0);
        $status  = ($input['status'] ?? '') === 'Approved' ? 'Approved' : 'Rejected';

        $cRes = $conn->query("SELECT item_id FROM claims WHERE id = $claimId");
        $cRow = $cRes ? $cRes->fetch_assoc() : null;
        if (!$cRow) send_json(['ok' => false, 'message' => 'Claim not found.'], 404);

        $stmt = $conn->prepare("UPDATE claims SET status = ? WHERE id = ?");
        $stmt->bind_param('si', $status, $claimId);
        $stmt->execute();

        if ($status === 'Approved') {
            $itemId = (int)$cRow['item_id'];
            $conn->query("UPDATE items SET status = 'Recovered' WHERE id = $itemId");
        }
        send_json(['ok' => true, 'message' => 'Claim ' . strtolower($status) . '.']);
    }

    send_json(['ok' => false, 'message' => 'Invalid request.'], 400);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>FindIt — Lost & Found Community</title>
<style>
@import url('https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@400;500;600;700;800&display=swap');

:root{
 --bg:#080e1b;--panel:#111b2d;--panel2:#17243a;--line:#25334a;
 --blue:#5678ff;--cyan:#4bd5e8;--orange:#ffad62;--white:#f5f7ff;
 --muted:#94a3ba;--green:#45d6a0;--red:#ff7185;
}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--white);min-height:100vh;overflow-x:hidden}
button,input,select,textarea{font:inherit}
button{cursor:pointer}
.app{display:flex;min-height:100vh}

/* SIDEBAR & DRAWER */
.sidebar{
 width:255px;background:linear-gradient(180deg,#0c1526,#09101e);border-right:1px solid var(--line);
 padding:24px 16px;position:fixed;inset:0 auto 0 0;z-index:40;display:flex;flex-direction:column;
 transition:transform .36s cubic-bezier(.22,1,.36,1),width .32s ease;
}
.sidebar.collapsed{transform:translateX(-100%)}
.sidebar-backdrop{
 position:fixed;inset:0;background:#040812b8;backdrop-filter:blur(4px);z-index:35;
 opacity:0;pointer-events:none;transition:opacity .3s ease;
}
.sidebar-backdrop.show{opacity:1;pointer-events:auto}

.logo{font:800 28px Manrope;letter-spacing:-1.5px;padding:0 12px 24px;display:flex;align-items:center;justify-content:space-between}
.logo span{color:var(--orange)}
.logo small{display:block;font:500 10px 'DM Sans';letter-spacing:3px;color:var(--muted);margin-top:3px}
.nav-label{font-size:10px;color:#63738e;font-weight:800;letter-spacing:2px;padding:12px 13px 6px}

.nav-btn{
 width:100%;border:0;background:transparent;color:#a9b6cc;padding:12px 14px;border-radius:12px;
 text-align:left;display:flex;align-items:center;gap:13px;margin:3px 0;font-size:13px;font-weight:600;
 transition:all .24s cubic-bezier(.22,1,.36,1);
}
.nav-btn .ico{font-size:17px;width:24px;text-align:center;transition:transform .25s ease}
.nav-btn:hover{background:#16233b;color:white;transform:translateX(4px)}
.nav-btn:hover .ico{transform:scale(1.15)}
.nav-btn.active{background:linear-gradient(100deg,#3b63db,#2544a6);color:white;box-shadow:0 8px 22px #3157c944}
.nav-btn.logout-btn{color:#ff8ea0;margin-top:8px}
.nav-btn.logout-btn:hover{background:#49212d;color:white}

.sidebar.animate-items .nav-btn{animation:slideNav .4s cubic-bezier(.22,1,.36,1) both}
.sidebar.animate-items .nav-btn:nth-child(3){animation-delay:.04s}
.sidebar.animate-items .nav-btn:nth-child(4){animation-delay:.08s}
.sidebar.animate-items .nav-btn:nth-child(5){animation-delay:.12s}
.sidebar.animate-items .nav-btn:nth-child(7){animation-delay:.16s}
.sidebar.animate-items .nav-btn:nth-child(8){animation-delay:.20s}
@keyframes slideNav{from{opacity:0;transform:translateX(-18px)}to{opacity:1;transform:translateX(0)}}

.sidebar-bottom{margin-top:auto;border:1px solid var(--line);background:var(--panel);padding:14px;border-radius:14px}
.sidebar-bottom p{font-size:12px;color:var(--muted);line-height:1.6}
.sidebar-bottom strong{display:block;margin-bottom:4px}

/* MAIN AREA & HAMBURGER */
.main{margin-left:255px;width:calc(100% - 255px);min-width:0;transition:margin-left .35s cubic-bezier(.22,1,.36,1),width .35s cubic-bezier(.22,1,.36,1)}
.main.expanded{margin-left:0;width:100%}

.topbar{height:72px;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;padding:0 3.5%;background:#0b1321ee;backdrop-filter:blur(10px);position:sticky;top:0;z-index:25;gap:10px}
.top-left{display:flex;align-items:center;gap:12px}
.menu-toggle{
 width:40px;height:40px;border-radius:11px;background:#131f34;border:1px solid var(--line);
 display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;transition:.25s;flex-shrink:0;
}
.menu-toggle:hover{border-color:var(--blue);background:#1a2944}
.menu-toggle span{
 display:block;width:18px;height:2px;background:var(--white);border-radius:4px;
 transition:transform .32s cubic-bezier(.22,1,.36,1),opacity .22s ease,width .25s ease;
}
.menu-toggle.open span:nth-child(1){transform:translateY(7px) rotate(45deg)}
.menu-toggle.open span:nth-child(2){opacity:0;width:0}
.menu-toggle.open span:nth-child(3){transform:translateY(-7px) rotate(-45deg)}

.top-title{font:700 16px Manrope;white-space:nowrap}
.top-right{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.user-chip{display:flex;align-items:center;gap:8px;background:#131f34;border:1px solid var(--line);padding:5px 10px 5px 6px;border-radius:14px}
.user-chip-info{line-height:1.2}
.user-chip-info strong{display:block;font-size:12px}
.user-chip-info small{font-size:10px;color:var(--orange);text-transform:uppercase;font-weight:700}
.avatar{height:34px;width:34px;border-radius:10px;background:linear-gradient(135deg,#547bff,#a36bff);display:grid;place-items:center;font-weight:800;font-size:13px;flex-shrink:0}

.content{max-width:1400px;margin:auto;padding:28px 3.5% 70px}
.page{display:block;animation:fadePage .28s ease}
@keyframes fadePage{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:translateY(0)}}
.hidden{display:none!important}
.eyebrow{color:var(--orange);font-size:10px;letter-spacing:2.5px;font-weight:800;text-transform:uppercase}
h1,h2,h3{font-family:Manrope}

/* HERO */
.hero{border:1px solid #31456b;border-radius:24px;padding:42px 5%;position:relative;overflow:hidden;background:radial-gradient(circle at 85% 20%,#3557a4 0,transparent 31%),linear-gradient(120deg,#172b50,#111b31 65%,#1b2850);display:grid;grid-template-columns:1.3fr .7fr;gap:20px;align-items:center;min-height:310px}
.hero:before{content:"";position:absolute;width:320px;height:320px;border:1px solid #ffffff19;border-radius:50%;right:6%;top:-120px;box-shadow:0 0 0 35px #ffffff08,0 0 0 75px #ffffff05;pointer-events:none}
.hero h1{font-size:clamp(34px,4.8vw,56px);line-height:1.08;letter-spacing:-1.5px;margin:12px 0}
.hero h1 span{color:var(--orange)}
.hero p{color:#b9c8df;max-width:540px;line-height:1.75;font-size:14px}
.hero-actions{display:flex;gap:10px;margin-top:22px;flex-wrap:wrap}
.hero-art{font-size:115px;text-align:center;position:relative;z-index:1;filter:drop-shadow(0 15px 35px #0008);animation:float 4s ease-in-out infinite}
@keyframes float{50%{transform:translateY(-12px)}}

/* BUTTONS */
.btn{border:0;border-radius:10px;padding:11px 16px;font-weight:700;font-size:12px;transition:.2s;display:inline-flex;align-items:center;justify-content:center;gap:6px;white-space:nowrap}
.btn:hover{transform:translateY(-2px);filter:brightness(1.1)}
.btn:disabled{opacity:.55;cursor:not-allowed;transform:none}
.primary{background:linear-gradient(120deg,#587bff,#3857dc);color:white;box-shadow:0 8px 22px #4567ef38}
.secondary{background:#ffffff14;color:white;border:1px solid #ffffff33}
.orange{background:var(--orange);color:#172033}
.danger{background:#49212d;color:#ff9aaa}
.ghost{background:#202e45;color:#dce6fa}
.success{background:#153e36;color:#67e2b7;border:1px solid #26675a}
.small{padding:8px 12px;font-size:11px}

/* STATS & CARDS */
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin:22px 0}
.stat{background:linear-gradient(145deg,#152238,#101a2b);border:1px solid var(--line);padding:18px;border-radius:16px;position:relative;overflow:hidden}
.stat:after{content:"";position:absolute;width:75px;height:75px;border-radius:50%;background:#5678ff12;right:-22px;top:-22px}
.stat-top{display:flex;justify-content:space-between;color:var(--muted);font-size:12px}
.stat-icon{font-size:18px}
.stat strong{display:block;font:800 28px Manrope;margin:12px 0 3px}
.stat small{font-size:11px;color:var(--muted)}
.section-head{display:flex;justify-content:space-between;align-items:center;gap:15px;margin:30px 0 16px;flex-wrap:wrap}
.section-head h2{font-size:20px}
.muted{color:var(--muted)}
.cards{display:grid;grid-template-columns:repeat(3,1fr);gap:16px}
.card{background:linear-gradient(145deg,#142138,#101a2b);border:1px solid var(--line);border-radius:16px;overflow:hidden;transition:.25s;display:flex;flex-direction:column}
.card:hover{transform:translateY(-4px);border-color:#536fae}
.item-visual{height:160px;background:radial-gradient(circle at 50% 50%,#314d80,#1a2942);display:grid;place-items:center;font-size:56px;position:relative;overflow:hidden;cursor:pointer}
.item-visual img{width:100%;height:100%;object-fit:cover}
.item-content{padding:16px;display:flex;flex-direction:column;flex:1}
.pill-row{display:flex;justify-content:space-between;align-items:center;gap:8px}
.pill{display:inline-block;padding:5px 10px;border-radius:30px;font-size:10px;font-weight:800;background:#273c68;color:#9db6ff;text-transform:uppercase}
.pill.found{background:#153e36;color:#67e2b7}
.pill.recovered{background:#3c3322;color:#ffd18c}
.item-content h3{font-size:16px;margin:11px 0 8px;cursor:pointer}
.item-content h3:hover{color:var(--orange)}
.item-meta{font-size:11px;color:var(--muted);line-height:1.9}
.item-description{font-size:12px;color:#b0bfd3;line-height:1.6;margin-top:8px;min-height:36px}
.item-actions{display:flex;gap:8px;margin-top:auto;padding-top:14px;flex-wrap:wrap}

/* PANELS & FORMS */
.panel{background:linear-gradient(145deg,#142138,#101a2b);border:1px solid var(--line);padding:24px;border-radius:18px}
.page-heading{margin:4px 0 22px}
.page-heading h1{font-size:30px;margin:8px 0}
.page-heading p{color:var(--muted);font-size:13px}
.filters{display:grid;grid-template-columns:2fr 1fr 1fr 1fr;gap:12px;margin:16px 0}
input,select,textarea{background:#0b1526;color:white;border:1px solid #2a3b55;border-radius:11px;padding:12px 14px;width:100%;outline:none;font-size:12px}
input:focus,select:focus,textarea:focus{border-color:var(--blue);box-shadow:0 0 0 3px #5678ff25}
option{background:#111b2d}

.report-wrapper{max-width:840px;margin:auto}
.type-selector{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:22px}
.type-card{border:2px solid var(--line);background:#0d1729;border-radius:15px;padding:16px;text-align:left;display:flex;align-items:center;gap:14px;transition:.25s;color:var(--white)}
.type-card.active-lost{border-color:var(--orange);background:linear-gradient(135deg,#2a2124,#121c30)}
.type-card.active-found{border-color:var(--green);background:linear-gradient(135deg,#132e2c,#121c30)}
.type-card .t-ico{font-size:28px;background:#16243d;width:50px;height:50px;border-radius:13px;display:grid;place-items:center;flex-shrink:0}
.type-card strong{display:block;font-size:14px;font-family:Manrope;margin-bottom:3px}
.type-card small{font-size:11px;color:var(--muted);line-height:1.4;display:block}

.form-section{border:1px solid #22314a;background:#0e1728;border-radius:15px;padding:18px;margin-bottom:16px}
.form-sec-title{display:flex;align-items:center;gap:10px;font:700 14px Manrope;color:#dce6fa;margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid #1e2c44}
.sec-badge{background:#243a66;color:#9bb6ff;font-size:11px;font-weight:800;padding:3px 9px;border-radius:20px}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.field{margin-bottom:14px;position:relative}
.field:last-child{margin-bottom:0}
.field label{display:block;font-size:11px;font-weight:700;color:#c5d2e7;margin-bottom:7px}
.field textarea{min-height:90px;resize:vertical}
.full{grid-column:1/-1}

.upload-box{border:1.5px dashed #364d75;border-radius:13px;padding:16px;text-align:center;background:#0a1220;cursor:pointer;transition:.2s;display:block}
.upload-box:hover{border-color:var(--blue);background:#101b30}
.upload-preview{max-height:130px;border-radius:10px;margin-top:10px;display:none;margin-inline:auto}

/* AUTH */
.auth-container{max-width:470px;margin:10px auto}
.auth-card{background:linear-gradient(155deg,#15233c,#0e1727);border:1px solid #2d4063;border-radius:22px;padding:28px;box-shadow:0 24px 60px #00000066}
.auth-header{text-align:center;margin-bottom:20px}
.auth-brand{font:800 30px Manrope;letter-spacing:-1.5px;display:inline-block;margin-bottom:4px}
.auth-brand span{color:var(--orange)}
.auth-tabs{display:grid;grid-template-columns:1fr 1fr;gap:6px;background:#09101d;padding:6px;border-radius:13px;border:1px solid var(--line);margin-bottom:20px}
.auth-tab{border:0;background:transparent;color:var(--muted);padding:10px;border-radius:10px;font-weight:700;font-size:13px;transition:.25s}
.auth-tab.active{background:linear-gradient(120deg,#587bff,#3857dc);color:white;box-shadow:0 6px 18px #4567ef44}

.pass-wrap{position:relative}
.pass-toggle{position:absolute;right:12px;top:50%;transform:translateY(-50%);background:none;border:0;color:#8faaff;font-size:11px;font-weight:700}
.strength-bar{height:4px;background:#1c2940;border-radius:4px;margin-top:7px;overflow:hidden}
.strength-fill{height:100%;width:0;transition:.3s;background:var(--red)}
.auth-footer-box{margin-top:18px;padding-top:16px;border-top:1px solid var(--line);text-align:center;font-size:12px;color:var(--muted)}
.auth-footer-box button{background:none;border:0;color:var(--orange);font-weight:800;text-decoration:underline;margin-left:4px}

.notice{background:#1a2c4a;color:#afc9f8;border:1px solid #2b456f;padding:12px;border-radius:11px;font-size:11px;line-height:1.6;margin-bottom:16px}
.table-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:13px;background:#111b2d}
table{width:100%;border-collapse:collapse;min-width:600px}
th,td{text-align:left;padding:13px;border-bottom:1px solid var(--line);font-size:11px}
th{color:#93a6c3;background:#17243a}
td{color:#d5dff0}
.empty{grid-column:1/-1;text-align:center;padding:40px 15px;background:#111b2d;border:1px dashed #334663;border-radius:15px;color:var(--muted);font-size:13px}
.empty strong{display:block;color:white;font:700 18px Manrope;margin-bottom:8px}

/* MATCHES & CHAT IN MODAL */
.match-box{background:#0b1526;border:1px solid #273957;border-radius:12px;padding:12px;margin-top:14px}
.match-item{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid #1a273d;font-size:11px}
.match-item:last-child{border-bottom:0}
.chat-box{background:#0b1526;border:1px solid #273957;border-radius:12px;padding:12px;margin-top:14px}
.chat-list{max-height:170px;overflow-y:auto;display:flex;flex-direction:column;gap:8px;margin-bottom:10px}
.chat-msg{background:#132038;border:1px solid #233554;padding:8px 10px;border-radius:10px;font-size:11px}
.chat-msg strong{color:var(--orange);font-size:11px}
.chat-msg small{display:block;color:var(--muted);font-size:10px;margin-top:3px}

/* MODAL */
.modal-backdrop{position:fixed;inset:0;background:#040812cc;backdrop-filter:blur(5px);z-index:50;display:grid;place-items:center;padding:18px}
.modal{background:#111b2d;border:1px solid #32476b;border-radius:20px;max-width:580px;width:100%;max-height:90vh;overflow-y:auto;padding:24px;position:relative}
.modal-close{position:absolute;right:16px;top:16px;background:#1e2d47;border:0;color:white;width:32px;height:32px;border-radius:10px;font-weight:800}
.modal-img{width:100%;height:210px;border-radius:14px;background:#1a2942;display:grid;place-items:center;font-size:70px;overflow:hidden;margin-bottom:16px}
.modal-img img{width:100%;height:100%;object-fit:cover}
.detail-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;background:#0c1525;border:1px solid var(--line);padding:14px;border-radius:12px;margin:14px 0;font-size:12px}
.detail-grid span{display:block;color:var(--muted);font-size:10px;text-transform:uppercase;margin-bottom:3px}

.cat-bar{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0 6px}
.cat-chip{background:#121e33;border:1px solid var(--line);color:#b9c8df;padding:7px 12px;border-radius:30px;font-size:11px;font-weight:600}
.cat-chip.active,.cat-chip:hover{background:#28427a;border-color:#5678ff;color:white}

.toast{position:fixed;bottom:22px;right:22px;background:#eaf0ff;color:#17243a;padding:13px 18px;border-radius:12px;z-index:99;box-shadow:0 10px 35px #0007;font-size:12px;font-weight:700}
footer{text-align:center;border-top:1px solid var(--line);padding:22px;color:#71839e;font-size:11px}

@media(max-width:950px){
 .sidebar{transform:translateX(-100%)}
 .sidebar.mobile-open{transform:translateX(0);box-shadow:20px 0 50px #000b}
 .main{margin-left:0;width:100%}
 .cards{grid-template-columns:repeat(2,1fr)}
 .stats{grid-template-columns:repeat(2,1fr)}
 .filters{grid-template-columns:1fr 1fr}
}
@media(max-width:650px){
 .topbar{height:64px;padding:0 12px}
 .user-chip-info{display:none}
 .content{padding:20px 12px 45px}
 .hero{grid-template-columns:1fr;padding:26px 20px;min-height:0}
 .hero-art{display:none}.hero h1{font-size:34px}
 .cards,.stats,.filters,.form-grid,.detail-grid,.type-selector{grid-template-columns:1fr}
 .full{grid-column:auto}
 .page-heading h1{font-size:24px}
 .auth-card{padding:22px 16px}
}
</style>
</head>
<body>
<div class="app">

<div class="sidebar-backdrop" id="sidebarBackdrop" onclick="closeSidebar()"></div>

<aside class="sidebar" id="sidebar">
 <div class="logo">
  <div>Find<span>It.</span><small>LOST & FOUND</small></div>
  <button type="button" class="btn ghost small" onclick="closeSidebar()" style="padding:6px 10px">✕</button>
 </div>
 <div class="nav-label">MAIN MENU</div>
 <button type="button" class="nav-btn active" data-page="home" onclick="showPage('home')"><span class="ico">⌂</span><span class="nav-text">Overview</span></button>
 <button type="button" class="nav-btn" data-page="browse" onclick="showPage('browse')"><span class="ico">⌕</span><span class="nav-text">Explore Items</span></button>
 <button type="button" class="nav-btn" data-page="report" onclick="showPage('report')"><span class="ico">＋</span><span class="nav-text">Report an Item</span></button>

 <div class="nav-label">ACCOUNT</div>
 <button type="button" class="nav-btn" data-page="dashboard" onclick="showPage('dashboard')"><span class="ico">▦</span><span class="nav-text">My Dashboard</span></button>
 <button type="button" class="nav-btn hidden" id="navAdminBtn" data-page="admin" onclick="showPage('admin')"><span class="ico">⚙</span><span class="nav-text">Admin Panel</span></button>
 <button type="button" class="nav-btn" id="navLoginBtn" data-page="auth" onclick="openAuth('login')"><span class="ico">⇥</span><span class="nav-text">Login</span></button>
 <button type="button" class="nav-btn" id="navSignupBtn" onclick="openAuth('register')"><span class="ico">✦</span><span class="nav-text">Create Account</span></button>
 <button type="button" class="nav-btn logout-btn hidden" id="navLogoutBtn" onclick="logout()"><span class="ico">⎋</span><span class="nav-text">Logout</span></button>

 <div class="sidebar-bottom"><strong>✦ FindIt Community</strong><p>Helping people reconnect with the things that matter.</p></div>
</aside>

<div class="main" id="mainArea">
 <header class="topbar">
  <div class="top-left">
   <button type="button" class="menu-toggle" id="menuToggleBtn" onclick="toggleSidebar()" aria-label="Toggle Menu">
    <span></span><span></span><span></span>
   </button>
   <div class="top-title" id="topTitle">Overview</div>
  </div>
  <div class="top-right">
   <div id="topAuthBtns" style="display:flex;gap:8px">
    <button type="button" class="btn ghost small" onclick="openAuth('login')">Login</button>
    <button type="button" class="btn primary small" onclick="openAuth('register')">Sign Up</button>
   </div>
   <div id="topUserBox" class="user-chip hidden">
    <div class="avatar" id="avatar">F</div>
    <div class="user-chip-info">
     <strong id="topUserName">Member</strong>
     <small id="topUserRole">Member</small>
    </div>
    <button type="button" class="btn danger small" onclick="logout()" style="margin-left:4px;padding:6px 10px">Logout</button>
   </div>
  </div>
 </header>

 <main class="content">

 <!-- 1. HOME -->
 <section id="home" class="page">
  <div class="hero">
   <div>
    <div class="eyebrow">✦ A smarter way to reconnect</div>
    <h1>Lost something?<br><span>Find it here.</span></h1>
    <p>Report lost belongings, post found items, spot possible matches automatically, and coordinate safe recovery.</p>
    <div class="hero-actions">
     <button type="button" class="btn orange" onclick="showPage('report')">＋ Report Item</button>
     <button type="button" class="btn secondary" onclick="showPage('browse')">Explore Reports →</button>
     <button type="button" class="btn ghost" id="heroSignupBtn" onclick="openAuth('register')">Create Account</button>
    </div>
   </div>
   <div class="hero-art">🔎</div>
  </div>

  <div class="stats">
   <div class="stat"><div class="stat-top">Total Reports <span class="stat-icon">▤</span></div><strong id="totalItems">0</strong><small>All community reports</small></div>
   <div class="stat"><div class="stat-top">Lost Items <span class="stat-icon">⌕</span></div><strong id="lostItems">0</strong><small>Currently reported lost</small></div>
   <div class="stat"><div class="stat-top">Found Items <span class="stat-icon">✧</span></div><strong id="foundItems">0</strong><small>Awaiting owner claim</small></div>
   <div class="stat"><div class="stat-top">Recovered <span class="stat-icon">✓</span></div><strong id="resolvedItems">0</strong><small>Successfully reunited</small></div>
  </div>

  <div class="section-head"><div><div class="eyebrow">DISCOVER</div><h2 style="margin-top:6px">Recently Reported Items</h2></div><button type="button" class="btn ghost" onclick="showPage('browse')">View All →</button></div>
  <div class="cards" id="homeItems"></div>

  <div class="section-head"><div><div class="eyebrow">SIMPLE PROCESS</div><h2 style="margin-top:6px">How FindIt Works</h2></div></div>
  <div class="cards">
   <div class="panel"><div style="font-size:28px">📝</div><h3 style="margin:12px 0">01. Report Item</h3><p class="muted" style="font-size:12px;line-height:1.7">Choose Lost or Found, add details, location, date, and upload a photo.</p></div>
   <div class="panel"><div style="font-size:28px">🔍</div><h3 style="margin:12px 0">02. Match & Claim</h3><p class="muted" style="font-size:12px;line-height:1.7">Check possible matches, submit ownership proof, and message to coordinate.</p></div>
   <div class="panel"><div style="font-size:28px">🤝</div><h3 style="margin:12px 0">03. Safe Recovery</h3><p class="muted" style="font-size:12px;line-height:1.7">Once verified and handed over, mark the item as Recovered.</p></div>
  </div>
 </section>

 <!-- 2. BROWSE -->
 <section id="browse" class="page hidden">
  <div class="page-heading"><div class="eyebrow">EXPLORE THE COMMUNITY</div><h1>Explore Lost & Found Items</h1><p>Filter by category, status, or keyword and click any item for details and matches.</p></div>
  <div class="cat-bar" id="quickCats">
   <button type="button" class="cat-chip active" onclick="quickFilterCat('',this)">All</button>
   <button type="button" class="cat-chip" onclick="quickFilterCat('Electronics',this)">📱 Electronics</button>
   <button type="button" class="cat-chip" onclick="quickFilterCat('Wallet',this)">👛 Wallet</button>
   <button type="button" class="cat-chip" onclick="quickFilterCat('Keys',this)">🔑 Keys</button>
   <button type="button" class="cat-chip" onclick="quickFilterCat('Documents',this)">📄 Documents</button>
   <button type="button" class="cat-chip" onclick="quickFilterCat('Bags',this)">🎒 Bags</button>
   <button type="button" class="cat-chip" onclick="quickFilterCat('Clothing',this)">🧥 Clothing</button>
  </div>
  <div class="filters">
   <input id="searchBox" placeholder="⌕  Search item name, location, color or description..." oninput="renderBrowse()">
   <select id="typeFilter" onchange="renderBrowse()"><option value="">All Types</option><option value="Lost">Lost Only</option><option value="Found">Found Only</option></select>
   <select id="categoryFilter" onchange="renderBrowse()"><option value="">All Categories</option><option>Electronics</option><option>Wallet</option><option>Keys</option><option>Documents</option><option>Bags</option><option>Clothing</option><option>Other</option></select>
   <select id="statusFilter" onchange="renderBrowse()"><option value="Active">Active Reports</option><option value="">All Statuses</option><option value="Recovered">Recovered Only</option></select>
  </div>
  <div class="cards" id="browseItems"></div>
 </section>

 <!-- 3. REPORT / EDIT ITEM -->
 <section id="report" class="page hidden">
  <div class="page-heading"><div class="eyebrow" id="reportEyebrow">SUBMIT A REPORT</div><h1 id="reportHeading">Report Lost or Found Item</h1><p id="reportSub">Share accurate details so the rightful owner can find it easily.</p></div>
  <div class="report-wrapper">
   <form id="reportForm" class="panel">
    <input type="hidden" id="editItemId" value="">
    <input type="hidden" id="reportType" value="Lost">
    <div class="type-selector" id="typeSelectorWrap">
     <button type="button" class="type-card active-lost" id="btnTypeLost" onclick="selectReportType('Lost')">
      <div class="t-ico">😟</div><div><strong>I Lost an Item</strong><small>Report something you misplaced.</small></div>
     </button>
     <button type="button" class="type-card" id="btnTypeFound" onclick="selectReportType('Found')">
      <div class="t-ico">🎉</div><div><strong>I Found an Item</strong><small>Help return something you discovered.</small></div>
     </button>
    </div>
    <div class="form-section">
     <div class="form-sec-title"><span class="sec-badge">STEP 01</span> Basic Item Information</div>
     <div class="form-grid">
      <div class="field"><label>ITEM TITLE / NAME *</label><input id="itemName" required placeholder="e.g. Black Leather Wallet"></div>
      <div class="field"><label>CATEGORY *</label><select id="itemCategory" required><option value="">-- Choose Category --</option><option value="Electronics">📱 Electronics</option><option value="Wallet">👛 Wallet</option><option value="Keys">🔑 Keys</option><option value="Documents">📄 Documents</option><option value="Bags">🎒 Bags</option><option value="Clothing">🧥 Clothing</option><option value="Other">📦 Other</option></select></div>
      <div class="field"><label>BRAND / MODEL (OPTIONAL)</label><input id="itemBrand" placeholder="e.g. Boat, Apple, Woodland"></div>
      <div class="field"><label>PRIMARY COLOR *</label><input id="itemColor" required placeholder="e.g. Black, Blue, Silver"></div>
     </div>
    </div>
    <div class="form-section">
     <div class="form-sec-title"><span class="sec-badge">STEP 02</span> Date & Location Details</div>
     <div class="form-grid">
      <div class="field"><label id="dateLabel">DATE LOST *</label><input type="date" id="itemDate" required></div>
      <div class="field"><label>APPROXIMATE TIME</label><input type="time" id="itemTime"></div>
      <div class="field full"><label id="locLabel">WHERE DID YOU LOSE IT? *</label><input id="itemLocation" required placeholder="e.g. Central Library, 1st Floor"></div>
     </div>
    </div>
    <div class="form-section">
     <div class="form-sec-title"><span class="sec-badge">STEP 03</span> Description & Verification</div>
     <div class="field"><label>PUBLIC DESCRIPTION *</label><textarea id="itemDescription" required placeholder="Describe visible features, condition, or contents..."></textarea></div>
     <div class="field"><label>PRIVATE VERIFICATION CLUE (OPTIONAL)</label><input id="itemSecretClue" placeholder="A hidden detail only the real owner would know"></div>
    </div>
    <div class="form-section" id="photoSectionWrap">
     <div class="form-sec-title"><span class="sec-badge">STEP 04</span> Photo (Optional)</div>
     <div class="form-grid">
      <div class="field"><label>UPLOAD PHOTO</label><label class="upload-box" for="itemFile"><div>📸 Choose Photo</div><img id="uploadPreview" class="upload-preview"></label><input type="file" id="itemFile" accept="image/*" class="hidden"></div>
      <div class="field"><label>OR IMAGE LINK</label><input type="url" id="itemImage" placeholder="https://example.com/photo.jpg"></div>
     </div>
    </div>
    <div style="display:flex;gap:12px;justify-content:flex-end">
     <button type="button" class="btn ghost" onclick="resetReportForm()">Reset</button>
     <button type="submit" class="btn primary" id="reportSubmitBtn">Publish Report →</button>
    </div>
   </form>
  </div>
 </section>

 <!-- 4. DASHBOARD -->
 <section id="dashboard" class="page hidden">
  <div class="page-heading"><div class="eyebrow">YOUR SPACE</div><h1>My Dashboard</h1><p>Manage your profile, reports, matches, and claim requests.</p></div>
  <div id="dashboardContent"></div>
 </section>

 <!-- 5. ADMIN PANEL -->
 <section id="admin" class="page hidden">
  <div class="page-heading"><div class="eyebrow">MANAGEMENT</div><h1>Admin Panel</h1><p>Verify ownership claims, manage reports, and review members.</p></div>
  <div id="adminContent"></div>
 </section>

 <!-- 6. AUTH -->
 <section id="auth" class="page hidden">
  <div class="auth-container">
   <div class="auth-card">
    <div class="auth-header">
     <div class="auth-brand">Find<span>It.</span></div>
     <p class="muted" id="authSubtitle" style="font-size:12px">Sign in to report items & manage claims</p>
    </div>
    <div class="auth-tabs">
     <button type="button" class="auth-tab active" id="tabLogin" onclick="openAuth('login')">Login</button>
     <button type="button" class="auth-tab" id="tabRegister" onclick="openAuth('register')">Sign Up</button>
    </div>
    <form id="authForm">
     <div id="signupFields" class="hidden">
      <div class="field"><label>FULL NAME *</label><input id="authName" placeholder="Your full name"></div>
      <div class="field"><label>CONTACT / PHONE (OPTIONAL)</label><input id="authContact" placeholder="Phone or contact info"></div>
     </div>
     <div class="field"><label>EMAIL ADDRESS *</label><input id="authEmail" type="email" required placeholder="name@example.com"></div>
     <div class="field">
      <label>PASSWORD *</label>
      <div class="pass-wrap">
       <input id="authPassword" type="password" required minlength="4" placeholder="Enter password" oninput="checkPassStrength(this.value)">
       <button type="button" class="pass-toggle" onclick="togglePass('authPassword',this)">Show</button>
      </div>
      <div class="strength-bar hidden" id="strengthWrap"><div class="strength-fill" id="strengthFill"></div></div>
     </div>
     <div class="field hidden" id="confirmField">
      <label>CONFIRM PASSWORD *</label>
      <div class="pass-wrap">
       <input id="authConfirm" type="password" minlength="4" placeholder="Re-enter password">
       <button type="button" class="pass-toggle" onclick="togglePass('authConfirm',this)">Show</button>
      </div>
     </div>
     <button type="submit" class="btn primary" style="width:100%;padding:13px;margin-top:6px" id="authSubmit">Login →</button>
    </form>
    <div class="auth-footer-box" id="authSwitch">Don't have an account? <button type="button" onclick="openAuth('register')">Create Account</button></div>
   </div>
  </div>
 </section>
 </main>
 <footer>FINDIT © 2026 &nbsp; • &nbsp; SMART LOST & FOUND</footer>
</div>
</div>

<div id="itemModal" class="modal-backdrop hidden" onclick="if(event.target===this)closeModal()"><div class="modal" id="modalBody"></div></div>
<div id="toast" class="toast hidden"></div>

<script>
let users=[], items=[], claims=[], messages=[], currentUser=null, authMode='login', uploadedBase64='';

function safe(v){return String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
function toast(msg){
 const el=document.getElementById('toast');
 el.textContent=msg;el.classList.remove('hidden');
 clearTimeout(window.toastTimer);window.toastTimer=setTimeout(()=>el.classList.add('hidden'),3000);
}

async function api(endpoint, payload=null){
 try{
  const opts = payload ? {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)} : {};
  const res = await fetch('?api=' + endpoint, opts);
  return await res.json();
 }catch(e){
  return {ok:false, message:'Unable to connect right now. Please try again.'};
 }
}

async function syncState(){
 const d = await api('state');
 if(d.ok){
  currentUser = d.user || null;
  items = d.items || [];
  claims = d.claims || [];
  messages = d.messages || [];
  users = d.users || [];
 }
 updateNav();
 renderHome();
 renderBrowse();
}

function toggleSidebar(){
 const sidebar=document.getElementById('sidebar'), main=document.getElementById('mainArea'), btn=document.getElementById('menuToggleBtn'), backdrop=document.getElementById('sidebarBackdrop');
 if(window.innerWidth<=950){
  const open=!sidebar.classList.contains('mobile-open');
  sidebar.classList.toggle('mobile-open',open);backdrop.classList.toggle('show',open);btn.classList.toggle('open',open);
  if(open){sidebar.classList.remove('animate-items');void sidebar.offsetWidth;sidebar.classList.add('animate-items');}
 }else{
  const col=!sidebar.classList.contains('collapsed');
  sidebar.classList.toggle('collapsed',col);main.classList.toggle('expanded',col);btn.classList.toggle('open',!col);
  if(!col){sidebar.classList.remove('animate-items');void sidebar.offsetWidth;sidebar.classList.add('animate-items');}
 }
}
function closeSidebar(){
 const sidebar=document.getElementById('sidebar'), backdrop=document.getElementById('sidebarBackdrop'), btn=document.getElementById('menuToggleBtn');
 if(window.innerWidth<=950){sidebar.classList.remove('mobile-open');backdrop.classList.remove('show');btn.classList.remove('open');}
 else{sidebar.classList.add('collapsed');document.getElementById('mainArea').classList.add('expanded');btn.classList.remove('open');}
}

function showPage(page){
 if((page==='report'||page==='dashboard')&&!currentUser){toast('Please sign in first.');openAuth('login');return;}
 if(page==='admin'&&(!currentUser||currentUser.role!=='admin')){showPage('home');return;}
 document.querySelectorAll('.page').forEach(p=>p.classList.add('hidden'));
 document.getElementById(page)?.classList.remove('hidden');
 document.querySelectorAll('.nav-btn').forEach(b=>b.classList.toggle('active',b.dataset.page===page));
 const titles={home:'Overview',browse:'Explore Items',report:document.getElementById('editItemId').value?'Edit Report':'Report an Item',dashboard:'My Dashboard',admin:'Admin Panel',auth:authMode==='login'?'Login':'Create Account'};
 document.getElementById('topTitle').textContent=titles[page]||'FindIt';
 if(window.innerWidth<=950)closeSidebar();
 if(page==='home')renderHome();
 if(page==='browse')renderBrowse();
 if(page==='report'){
  const d=document.getElementById('itemDate');
  if(d&&!d.value)d.value=new Date().toISOString().split('T')[0];
 }
 if(page==='dashboard')renderDashboard();
 if(page==='admin')renderAdmin();
 window.scrollTo({top:0,behavior:'smooth'});
}

function updateNav(){
 const loggedIn=!!currentUser;
 const isAdmin=loggedIn&&currentUser.role==='admin';
 document.getElementById('topAuthBtns').classList.toggle('hidden',loggedIn);
 document.getElementById('topUserBox').classList.toggle('hidden',!loggedIn);
 document.getElementById('navLoginBtn').classList.toggle('hidden',loggedIn);
 document.getElementById('navSignupBtn').classList.toggle('hidden',loggedIn);
 document.getElementById('navLogoutBtn').classList.toggle('hidden',!loggedIn);
 document.getElementById('navAdminBtn').classList.toggle('hidden',!isAdmin);
 document.getElementById('heroSignupBtn')?.classList.toggle('hidden',loggedIn);
 if(loggedIn){
  document.getElementById('avatar').textContent=(currentUser.name||'U').charAt(0).toUpperCase();
  document.getElementById('topUserName').textContent=currentUser.name;
  document.getElementById('topUserRole').textContent=isAdmin?'Admin':'Member';
 }
}

function openAuth(mode){
 authMode=mode;
 const isSignup=mode==='register';
 document.getElementById('tabLogin').classList.toggle('active',!isSignup);
 document.getElementById('tabRegister').classList.toggle('active',isSignup);
 document.getElementById('signupFields').classList.toggle('hidden',!isSignup);
 document.getElementById('confirmField').classList.toggle('hidden',!isSignup);
 document.getElementById('strengthWrap').classList.toggle('hidden',!isSignup);
 document.getElementById('authName').required=isSignup;
 document.getElementById('authConfirm').required=isSignup;
 document.getElementById('authSubtitle').textContent=isSignup?'Create an account to report items & submit claims':'Sign in to report items & manage claims';
 document.getElementById('authSubmit').textContent=isSignup?'Create Account →':'Login →';
 document.getElementById('authSwitch').innerHTML=isSignup?'Already have an account? <button type="button" onclick="openAuth(\'login\')">Login here</button>':'Don\'t have an account? <button type="button" onclick="openAuth(\'register\')">Create Account</button>';
 document.getElementById('authForm').reset();
 document.getElementById('strengthFill').style.width='0%';
 showPage('auth');
}
function togglePass(id,btn){const inp=document.getElementById(id);inp.type=inp.type==='password'?'text':'password';btn.textContent=inp.type==='password'?'Show':'Hide';}
function checkPassStrength(val){
 const fill=document.getElementById('strengthFill');
 let s=0;if(val.length>=4)s+=35;if(val.length>=7)s+=30;if(/[0-9!@#$%^&*]/.test(val))s+=35;
 fill.style.width=s+'%';fill.style.background=s<40?'var(--red)':s<80?'var(--orange)':'var(--green)';
}

document.getElementById('authForm').addEventListener('submit',async e=>{
 e.preventDefault();
 const email=document.getElementById('authEmail').value.trim();
 const password=document.getElementById('authPassword').value;
 if(authMode==='register'){
  const name=document.getElementById('authName').value.trim();
  const contact=document.getElementById('authContact').value.trim();
  const confirm=document.getElementById('authConfirm').value;
  if(password!==confirm)return toast('Passwords do not match.');
  const r=await api('register',{name,contact,email,password});
  toast(r.message);
  if(r.ok){await syncState();showPage('home');}
 }else{
  const r=await api('login',{email,password});
  toast(r.message);
  if(r.ok){await syncState();showPage(r.user?.role==='admin'?'admin':'home');}
 }
});

async function logout(){
 await api('logout');
 currentUser=null;updateNav();toast('Logged out successfully.');showPage('home');
}

function selectReportType(type){
 document.getElementById('reportType').value=type;
 document.getElementById('btnTypeLost').className='type-card'+(type==='Lost'?' active-lost':'');
 document.getElementById('btnTypeFound').className='type-card'+(type==='Found'?' active-found':'');
 document.getElementById('dateLabel').textContent=type==='Lost'?'DATE LOST *':'DATE FOUND *';
 document.getElementById('locLabel').textContent=type==='Lost'?'WHERE DID YOU LOSE IT? *':'WHERE DID YOU FIND IT? *';
}

document.getElementById('itemFile').addEventListener('change',e=>{
 const file=e.target.files[0], prev=document.getElementById('uploadPreview');
 if(!file){uploadedBase64='';prev.style.display='none';return;}
 if(file.size>2*1024*1024){toast('Please choose an image under 2MB.');e.target.value='';return;}
 const reader=new FileReader();
 reader.onload=()=>{uploadedBase64=reader.result;prev.src=uploadedBase64;prev.style.display='block';};
 reader.readAsDataURL(file);
});

function startEditItem(id){
 const item=items.find(i=>i.id===id);
 if(!item)return;
 document.getElementById('editItemId').value=item.id;
 document.getElementById('reportEyebrow').textContent='UPDATE REPORT';
 document.getElementById('reportHeading').textContent='Edit Item Report';
 document.getElementById('reportSub').textContent='Update item details or verification notes.';
 document.getElementById('typeSelectorWrap').classList.add('hidden');
 document.getElementById('photoSectionWrap').classList.add('hidden');
 document.getElementById('itemName').value=item.name;
 document.getElementById('itemCategory').value=item.category;
 document.getElementById('itemBrand').value=item.brand||'';
 document.getElementById('itemColor').value=item.color||'';
 document.getElementById('itemDate').value=item.date;
 document.getElementById('itemTime').value=item.time||'';
 document.getElementById('itemLocation').value=item.location;
 document.getElementById('itemDescription').value=item.description;
 document.getElementById('itemSecretClue').value=item.secretClue||'';
 document.getElementById('reportSubmitBtn').textContent='Save Changes →';
 showPage('report');
}

function resetReportForm(){
 document.getElementById('reportForm').reset();
 document.getElementById('editItemId').value='';
 document.getElementById('reportEyebrow').textContent='SUBMIT A REPORT';
 document.getElementById('reportHeading').textContent='Report Lost or Found Item';
 document.getElementById('reportSub').textContent='Share accurate details so the rightful owner can find it easily.';
 document.getElementById('typeSelectorWrap').classList.remove('hidden');
 document.getElementById('photoSectionWrap').classList.remove('hidden');
 document.getElementById('reportSubmitBtn').textContent='Publish Report →';
 uploadedBase64='';document.getElementById('uploadPreview').style.display='none';
 selectReportType('Lost');document.getElementById('itemDate').value=new Date().toISOString().split('T')[0];
}

document.getElementById('reportForm').addEventListener('submit',async e=>{
 e.preventDefault();
 const editId=document.getElementById('editItemId').value;
 if(editId){
  const r=await api('update_item',{
   id:Number(editId),
   name:document.getElementById('itemName').value.trim(),
   category:document.getElementById('itemCategory').value,
   brand:document.getElementById('itemBrand').value.trim(),
   color:document.getElementById('itemColor').value.trim(),
   location:document.getElementById('itemLocation').value.trim(),
   description:document.getElementById('itemDescription').value.trim(),
   secretClue:document.getElementById('itemSecretClue').value.trim()
  });
  toast(r.message);
  if(r.ok){resetReportForm();await syncState();showPage('dashboard');}
  return;
 }
 const payload={
  type:document.getElementById('reportType').value,
  name:document.getElementById('itemName').value.trim(),
  category:document.getElementById('itemCategory').value,
  brand:document.getElementById('itemBrand').value.trim(),
  color:document.getElementById('itemColor').value.trim(),
  date:document.getElementById('itemDate').value,
  time:document.getElementById('itemTime').value,
  location:document.getElementById('itemLocation').value.trim(),
  description:document.getElementById('itemDescription').value.trim(),
  secretClue:document.getElementById('itemSecretClue').value.trim(),
  image:uploadedBase64||document.getElementById('itemImage').value.trim()
 };
 const r=await api('create_item',payload);
 toast(r.message);
 if(r.ok){resetReportForm();await syncState();showPage('dashboard');}
});

function findPossibleMatches(item){
 const opposite = item.type==='Lost'?'Found':'Lost';
 const wordsA = (item.name+' '+item.color+' '+item.location).toLowerCase().split(/\W+/).filter(w=>w.length>2);
 return items.filter(other=>{
  if(other.id===item.id || other.type!==opposite || other.status!=='Active') return false;
  let score=0;
  if(other.category===item.category) score+=2;
  if(other.color && item.color && other.color.toLowerCase()===item.color.toLowerCase()) score+=2;
  const textB=(other.name+' '+other.color+' '+other.location+' '+other.description).toLowerCase();
  wordsA.forEach(w=>{ if(textB.includes(w)) score+=1; });
  return score>=2;
 }).slice(0,3);
}

const emoji={Electronics:'📱',Wallet:'👛',Keys:'🔑',Documents:'📄',Bags:'🎒',Clothing:'🧥',Other:'📦'};
function itemCard(item){
 const visual=item.image?`<img src="${safe(item.image)}" alt="${safe(item.name)}" onerror="this.parentElement.innerHTML='<span>${emoji[item.category]||'📦'}</span>'">`:`<span>${emoji[item.category]||'📦'}</span>`;
 const pill=item.status==='Recovered'?'recovered':item.type==='Found'?'found':'';
 const claimed=currentUser&&claims.some(c=>c.itemId===item.id&&c.userId===currentUser.id);
 const matchCount=findPossibleMatches(item).length;
 return `<article class="card">
  <div class="item-visual" onclick="openItemModal(${item.id})">${visual}</div>
  <div class="item-content">
   <div class="pill-row">
    <span class="pill ${pill}">${safe(item.status==='Recovered'?'✓ Recovered':item.type+' ITEM')}</span>
    <span class="muted" style="font-size:11px">${matchCount?`✦ ${matchCount} match${matchCount>1?'es':''}`:safe(item.date)}</span>
   </div>
   <h3 onclick="openItemModal(${item.id})">${safe(item.name)}</h3>
   <div class="item-meta">▦ ${safe(item.category)}${item.color?' ('+safe(item.color)+')':''} • ◉ ${safe(item.location)}<br>👤 ${safe(item.owner)}</div>
   <p class="item-description">${safe(item.description).slice(0,105)}</p>
   <div class="item-actions">
    <button type="button" class="btn ghost small" onclick="openItemModal(${item.id})">View Details</button>
    ${item.status==='Active'&&(!currentUser||item.userId!==currentUser.id)?(claimed?`<button type="button" class="btn success small" onclick="openItemModal(${item.id},false,true)">💬 Chat / Claim</button>`:`<button type="button" class="btn primary small" onclick="openItemModal(${item.id},true,false)">Request Claim</button>`):''}
   </div>
  </div>
 </article>`;
}

function openItemModal(id,focusClaim=false,focusChat=false){
 const item=items.find(i=>i.id===id);if(!item)return;
 const visual=item.image?`<img src="${safe(item.image)}">`:`<span>${emoji[item.category]||'📦'}</span>`;
 const pill=item.status==='Recovered'?'recovered':item.type==='Found'?'found':'';
 const existing=currentUser?claims.find(c=>c.itemId===item.id&&c.userId===currentUser.id):null;
 const isOwner=currentUser&&item.userId===currentUser.id;
 const canChat=currentUser&&(currentUser.role==='admin'||isOwner||!!existing);
 const itemMsgs=messages.filter(m=>m.itemId===item.id);
 const matches=findPossibleMatches(item);

 let actionHTML=item.status==='Recovered'?`<div class="notice" style="margin-bottom:0">✓ This item has been recovered.</div>`
  :isOwner?`<div class="notice" style="margin-bottom:0">You posted this item. Manage it from your dashboard.</div>`
  :existing?`<div class="notice" style="margin-bottom:0">Your claim status: <strong>${safe(existing.status)}</strong></div>`
  :`<form onsubmit="submitClaim(event,${item.id})" style="margin-top:12px"><div class="field"><label>OWNERSHIP PROOF *</label><textarea id="claimProofInput" required style="min-height:70px" placeholder="Share a detail only the owner would know..."></textarea></div><button type="submit" class="btn primary" style="width:100%">Submit Claim →</button></form>`;

 let matchHTML = matches.length ? `<div class="match-box"><div class="eyebrow" style="margin-bottom:6px">✦ POSSIBLE MATCHES</div>${matches.map(m=>`<div class="match-item"><div><strong>${safe(m.name)}</strong> <span class="muted">(${safe(m.type)} • ${safe(m.location)})</span></div><button type="button" class="btn ghost small" onclick="openItemModal(${m.id})">Open</button></div>`).join('')}</div>` : '';

 let chatHTML = canChat ? `<div class="chat-box">
  <div class="eyebrow" style="margin-bottom:8px">💬 COORDINATION MESSAGES</div>
  <div class="chat-list">${itemMsgs.length?itemMsgs.map(m=>`<div class="chat-msg"><strong>${safe(m.senderName)}</strong>: ${safe(m.body)}<small>${safe(m.created||'')}</small></div>`).join(''):'<div class="muted" style="font-size:11px">No messages yet. Share handover or verification details here.</div>'}</div>
  <form onsubmit="sendItemMessage(event,${item.id})" style="display:flex;gap:8px">
   <input id="chatInput" required placeholder="Write a message..." style="padding:9px 12px">
   <button type="submit" class="btn primary small">Send</button>
  </form>
 </div>` : '';

 document.getElementById('modalBody').innerHTML=`<button type="button" class="modal-close" onclick="closeModal()">✕</button><div class="modal-img">${visual}</div><span class="pill ${pill}">${safe(item.status==='Recovered'?'✓ Recovered':item.type+' ITEM')}</span><h2 style="margin:10px 0 6px">${safe(item.name)}</h2><p class="muted" style="font-size:13px">${safe(item.description)}</p><div class="detail-grid"><div><span>Category</span><strong>${safe(item.category)}</strong></div><div><span>Color</span><strong>${safe(item.color||'—')}</strong></div><div><span>Date</span><strong>${safe(item.date)}</strong></div><div><span>Location</span><strong>${safe(item.location)}</strong></div></div>${actionHTML}${matchHTML}${chatHTML}`;
 document.getElementById('itemModal').classList.remove('hidden');
 if(focusClaim)setTimeout(()=>document.getElementById('claimProofInput')?.focus(),100);
 if(focusChat)setTimeout(()=>document.getElementById('chatInput')?.focus(),100);
}
function closeModal(){document.getElementById('itemModal').classList.add('hidden');}

async function submitClaim(e,id){
 e.preventDefault();
 if(!currentUser){closeModal();toast('Please sign in first.');openAuth('login');return;}
 const proof=document.getElementById('claimProofInput').value.trim();
 const r=await api('create_claim',{itemId:id,proof});
 toast(r.message);
 if(r.ok){await syncState();openItemModal(id,false,true);}
}

async function sendItemMessage(e,itemId){
 e.preventDefault();
 const body=document.getElementById('chatInput').value.trim();
 if(!body)return;
 const r=await api('send_message',{itemId,body});
 toast(r.message);
 if(r.ok){await syncState();openItemModal(itemId,false,true);}
}

function quickFilterCat(cat,btn){
 document.getElementById('categoryFilter').value=cat;
 document.querySelectorAll('.cat-chip').forEach(c=>c.classList.remove('active'));
 btn?.classList.add('active');renderBrowse();
}

function renderHome(){
 document.getElementById('totalItems').textContent=items.length;
 document.getElementById('lostItems').textContent=items.filter(i=>i.type==='Lost'&&i.status==='Active').length;
 document.getElementById('foundItems').textContent=items.filter(i=>i.type==='Found'&&i.status==='Active').length;
 document.getElementById('resolvedItems').textContent=items.filter(i=>i.status==='Recovered').length;
 const latest=items.slice(0,3);
 document.getElementById('homeItems').innerHTML=latest.length?latest.map(itemCard).join(''):'<div class="empty"><strong>No reports yet</strong>Be the first to report an item.</div>';
}

function renderBrowse(){
 const q=(document.getElementById('searchBox')?.value||'').toLowerCase();
 const type=document.getElementById('typeFilter')?.value||'';
 const cat=document.getElementById('categoryFilter')?.value||'';
 const st=document.getElementById('statusFilter')?.value||'';
 const list=items.filter(i=>(!st||i.status===st)&&(!type||i.type===type)&&(!cat||i.category===cat)&&[i.name,i.description,i.location,i.category,i.color].some(v=>String(v||'').toLowerCase().includes(q)));
 document.getElementById('browseItems').innerHTML=list.length?list.map(itemCard).join(''):'<div class="empty"><strong>No matching reports</strong>Try another search or filter.</div>';
}

function renderDashboard(){
 const area=document.getElementById('dashboardContent');
 if(!currentUser){area.innerHTML='<div class="empty">Please sign in first.</div>';return;}
 const mine=items.filter(i=>i.userId===currentUser.id);
 const mineClaims=claims.filter(c=>c.userId===currentUser.id);
 area.innerHTML=`
 <div class="stats">
  <div class="stat"><div class="stat-top">My Reports</div><strong>${mine.length}</strong></div>
  <div class="stat"><div class="stat-top">Active</div><strong>${mine.filter(i=>i.status==='Active').length}</strong></div>
  <div class="stat"><div class="stat-top">My Claims</div><strong>${mineClaims.length}</strong></div>
  <div class="stat"><div class="stat-top">Recovered</div><strong>${mine.filter(i=>i.status==='Recovered').length}</strong></div>
 </div>

 <div class="panel" style="margin-bottom:22px">
  <h3 style="margin-bottom:12px">Profile Details</h3>
  <form id="profileForm" class="form-grid">
   <div class="field"><label>DISPLAY NAME *</label><input id="profName" required value="${safe(currentUser.name)}"></div>
   <div class="field"><label>CONTACT INFO</label><input id="profContact" value="${safe(currentUser.contact||'')}" placeholder="Phone or contact info"></div>
   <div class="full" style="display:flex;justify-content:flex-end"><button type="submit" class="btn primary small">Update Profile</button></div>
  </form>
 </div>

 <div class="section-head"><h2>My Submitted Reports</h2><button type="button" class="btn primary" onclick="resetReportForm();showPage('report')">＋ New Report</button></div>
 ${mine.length?`<div class="table-wrap"><table><tr><th>Item</th><th>Type</th><th>Location</th><th>Status</th><th>Actions</th></tr>${mine.map(i=>`<tr><td><strong>${safe(i.name)}</strong></td><td>${safe(i.type)}</td><td>${safe(i.location)}</td><td>${safe(i.status)}</td><td style="display:flex;gap:6px;flex-wrap:wrap"><button type="button" class="btn ghost small" onclick="startEditItem(${i.id})">Edit</button>${i.status==='Active'?`<button type="button" class="btn success small" onclick="markRecovered(${i.id})">Mark Recovered</button>`:''}<button type="button" class="btn danger small" onclick="deleteItem(${i.id})">Delete</button></td></tr>`).join('')}</table></div>`:'<div class="empty">You have not posted any reports yet.</div>'}

 <div class="section-head"><h2>My Claim Requests</h2></div>
 ${mineClaims.length?`<div class="table-wrap"><table><tr><th>Item</th><th>Proof</th><th>Status</th><th>Thread</th></tr>${mineClaims.map(c=>{const badge=c.status==='Approved'?'success':c.status==='Rejected'?'danger':'ghost';return `<tr><td><strong>${safe(items.find(i=>i.id===c.itemId)?.name||'Item')}</strong></td><td>${safe(c.proof)}</td><td><span class="btn ${badge} small" style="cursor:default">${safe(c.status)}</span></td><td><button type="button" class="btn ghost small" onclick="openItemModal(${c.itemId},false,true)">Open Chat</button></td></tr>`;}).join('')}</table></div>`:'<div class="empty">No claim requests yet.</div>'}`;

 document.getElementById('profileForm').addEventListener('submit',async e=>{
  e.preventDefault();
  const r=await api('update_profile',{
   name:document.getElementById('profName').value.trim(),
   contact:document.getElementById('profContact').value.trim()
  });
  toast(r.message);
  if(r.ok){await syncState();renderDashboard();}
 });
}

function renderAdmin(){
 const area=document.getElementById('adminContent');
 if(!currentUser||currentUser.role!=='admin'){
  area.innerHTML='<div class="empty"><strong>Access Restricted</strong>Please sign in with an administrator account.</div>';
  return;
 }
 area.innerHTML=`
 <div class="stats">
  <div class="stat"><div class="stat-top">All Reports</div><strong>${items.length}</strong></div>
  <div class="stat"><div class="stat-top">Pending Claims</div><strong>${claims.filter(c=>c.status==='Pending').length}</strong></div>
  <div class="stat"><div class="stat-top">Members</div><strong>${users.length}</strong></div>
  <div class="stat"><div class="stat-top">Recovered</div><strong>${items.filter(i=>i.status==='Recovered').length}</strong></div>
 </div>
 <div class="section-head"><h2>Claim Verification Queue</h2></div>
 ${claims.length?`<div class="table-wrap"><table><tr><th>Item & Clue</th><th>Claimant</th><th>Proof</th><th>Status</th><th>Action</th></tr>${claims.map(c=>{const it=items.find(i=>i.id===c.itemId);return `<tr><td><strong>${safe(it?.name||'Removed')}</strong>${it?.secretClue?`<br><small style="color:var(--orange)">Clue: ${safe(it.secretClue)}</small>`:''}</td><td>${safe(c.name)}</td><td>${safe(c.proof)}</td><td>${safe(c.status)}</td><td style="display:flex;gap:6px;flex-wrap:wrap">${c.status==='Pending'?`<button type="button" class="btn primary small" onclick="updateClaim(${c.id},'Approved')">Approve</button> <button type="button" class="btn danger small" onclick="updateClaim(${c.id},'Rejected')">Reject</button>`:safe(c.status)} <button type="button" class="btn ghost small" onclick="openItemModal(${c.itemId},false,true)">Chat</button></td></tr>`;}).join('')}</table></div>`:'<div class="empty">No claims yet.</div>'}
 <div class="section-head"><h2>All Item Reports</h2></div>
 ${items.length?`<div class="table-wrap"><table><tr><th>Item</th><th>Type</th><th>Owner</th><th>Status</th><th>Actions</th></tr>${items.map(i=>`<tr><td><strong>${safe(i.name)}</strong></td><td>${safe(i.type)}</td><td>${safe(i.owner)}</td><td>${safe(i.status)}</td><td style="display:flex;gap:6px;flex-wrap:wrap">${i.status==='Active'?`<button type="button" class="btn success small" onclick="markRecovered(${i.id})">Recover</button>`:''} <button type="button" class="btn danger small" onclick="deleteItem(${i.id})">Delete</button></td></tr>`).join('')}</table></div>`:'<div class="empty">No items.</div>'}
 <div class="section-head"><h2>Registered Members</h2></div>
 <div class="table-wrap"><table><tr><th>Name</th><th>Email</th><th>Contact</th><th>Role</th></tr>${users.map(u=>`<tr><td>${safe(u.name)}</td><td>${safe(u.email)}</td><td>${safe(u.contact||'—')}</td><td>${safe(u.role)}</td></tr>`).join('')}</table></div>`;
}

async function markRecovered(id){const r=await api('recover_item',{id});toast(r.message);await syncState();if(currentUser?.role==='admin')renderAdmin();else renderDashboard();}
async function deleteItem(id){if(!confirm('Delete this report?'))return;const r=await api('delete_item',{id});toast(r.message);await syncState();if(currentUser?.role==='admin')renderAdmin();else renderDashboard();}
async function updateClaim(id,status){const r=await api('update_claim',{id,status});toast(r.message);await syncState();renderAdmin();}

if(window.innerWidth>950)document.getElementById('menuToggleBtn').classList.add('open');
syncState();
</script>
</body>
</html>
