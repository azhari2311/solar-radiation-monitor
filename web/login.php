<?php
// Login dashboard utama (index.php). User & password: auth_utama.php (tanpa database).
// Desain dipoles 15 Des 2026 dengan panduan "unslop" (heydamir, CC BY 4.0), sama dengan index.php.
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/auth_utama.php';

if (sudahLogin()) { header('Location: index.php'); exit; }

$pesan = '';
$user  = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim((string)($_POST['username'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');
    if ($user === '' || $pass === '') {
        $pesan = 'Username dan password wajib diisi';
    } elseif (cobaLogin($user, $pass)) {
        header('Location: index.php');
        exit;
    } else {
        $pesan = 'Username atau password salah';
    }
}

// Warna titik kebun = warna kartu di index.php
$KEBUN = array(
    'Ajinembah'  => '#D97B29',
    'Dokan'      => '#2E7D9A',
    'Nagalingga' => '#5C7A2E',
    'Portibi'    => '#7B4DA0',
    'SMIK'       => '#C0392B',
);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light">
<title>Masuk — Monitor Radiasi</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{
  --acc:#EA580C; --acc-ink:#C2410C;
  --bg:#F5F5F5; --card:#FFFFFF; --raised:#F4F4F5;
  --text:#171717; --text2:#525252; --muted:#737373;
  --line:rgba(23,23,23,.09); --line-strong:rgba(23,23,23,.16);
  --sb-bg:#141415; --sb-line:rgba(237,237,237,.08);
  --sb-txt:#EDEDED; --sb-txt2:#A1A1A6; --sb-muted:#85858B;
  --bad:#B91C1C; --bad-bg:#FEF2F2;
  --ease:cubic-bezier(.22,1,.36,1);
  color-scheme:light;
}
*{box-sizing:border-box;margin:0;padding:0;}
body{
  min-height:100vh;display:flex;
  background:var(--bg);color:var(--text);
  font-family:'Inter',-apple-system,BlinkMacSystemFont,sans-serif;
  -webkit-font-smoothing:antialiased;
}
.ico{fill:none;stroke:currentColor;stroke-width:1.5;stroke-linecap:round;stroke-linejoin:round;flex-shrink:0;}

/* Panel kiri — sama dengan sidebar dashboard */
.side{
  width:42%;max-width:520px;background:var(--sb-bg);color:var(--sb-txt);
  display:flex;flex-direction:column;justify-content:space-between;padding:48px 44px;
}
.mark{color:var(--acc);display:flex;}
.mark .ico{width:28px;height:28px;}
.side h1{font-size:28px;font-weight:500;line-height:1.2;margin-top:24px;}
.side p{font-size:14px;color:var(--sb-txt2);margin-top:12px;line-height:1.6;max-width:340px;}
.kebun{margin-top:32px;max-width:280px;border-top:1px solid var(--sb-line);}
.kebun li{
  list-style:none;display:flex;align-items:center;gap:10px;
  height:36px;border-bottom:1px solid var(--sb-line);
  font-size:13px;color:var(--sb-txt);
}
.kebun i{width:8px;height:8px;border-radius:50%;flex-shrink:0;}
.side small{font-size:12px;color:var(--sb-muted);}

/* Form */
.wrap{flex:1;display:flex;align-items:center;justify-content:center;padding:32px 16px;}
.card{
  width:100%;max-width:380px;background:var(--card);border:1px solid var(--line);
  border-radius:16px;padding:32px 28px;box-shadow:0 8px 24px rgba(0,0,0,.06);
}
.card .mark{display:none;margin-bottom:16px;}
.card h2{font-size:20px;font-weight:600;}
.card .sub{font-size:13px;color:var(--muted);margin-top:4px;}
label{display:block;font-size:13px;font-weight:500;color:var(--text2);margin:20px 0 8px;}
input{
  width:100%;height:44px;border:1px solid var(--line-strong);border-radius:10px;
  padding:0 12px;font:inherit;font-size:14px;color:var(--text);background:var(--card);
  transition:border-color .15s var(--ease),box-shadow .15s var(--ease);
}
input:hover{border-color:rgba(23,23,23,.24);}
input:focus{outline:none;border-color:var(--acc);box-shadow:0 0 0 3px rgba(234,88,12,.14);}
.pw{position:relative;}
.pw input{padding-right:84px;}
.pw button{
  position:absolute;right:6px;top:6px;height:32px;padding:0 10px;border:0;border-radius:6px;
  background:transparent;color:var(--muted);font:inherit;font-size:12px;font-weight:500;cursor:pointer;
  transition:background-color .15s var(--ease),color .15s var(--ease);
}
.pw button:hover{background:var(--raised);color:var(--text);}
.pw button:focus-visible{outline:2px solid var(--acc);outline-offset:1px;}
.btn{
  width:100%;height:44px;margin-top:24px;border:0;border-radius:10px;cursor:pointer;
  background:var(--text);color:#fff;
  font:inherit;font-size:14px;font-weight:500;
  transition:background-color .15s var(--ease),transform .12s var(--ease);
}
.btn:hover{background:#2a2a2a;}
.btn:active{transform:scale(.98);}
.btn:focus-visible{outline:2px solid var(--acc);outline-offset:2px;}
.err{
  margin-top:20px;padding:10px 12px;border-radius:8px;font-size:13px;
  background:var(--bad-bg);color:var(--bad);border:1px solid rgba(185,28,28,.16);
}

@media (max-width:820px){
  .side{display:none;}
  .card .mark{display:flex;}
}
</style>
</head>
<body>
<aside class="side">
  <div>
    <div class="mark"><svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg></div>
    <h1>Monitor radiasi<br>matahari</h1>
    <p>Total kJ harian dan per sesi siram dari sensor di tiap kebun.</p>
    <ul class="kebun">
<?php foreach ($KEBUN as $nama => $warna): ?>
      <li><i style="background:<?= $warna ?>"></i><?= $nama ?></li>
<?php endforeach; ?>
    </ul>
  </div>
  <small>Dashboard utama &middot; <?= date('Y') ?></small>
</aside>

<main class="wrap">
  <form class="card" method="post" autocomplete="on">
    <div class="mark"><svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg></div>
    <h2>Masuk</h2>
    <div class="sub">Dashboard radiasi matahari, semua kebun</div>

    <?php if ($pesan !== ''): ?>
      <div class="err" role="alert"><?= htmlspecialchars($pesan) ?></div>
    <?php endif; ?>

    <label for="username">Username</label>
    <input id="username" name="username" type="text" autocomplete="username" required autofocus
           value="<?= htmlspecialchars($user) ?>">

    <label for="password">Password</label>
    <div class="pw">
      <input id="password" name="password" type="password" autocomplete="current-password" required>
      <button type="button" onclick="var i=document.getElementById('password');var t=i.type==='password';i.type=t?'text':'password';this.textContent=t?'Sembunyikan':'Lihat';">Lihat</button>
    </div>

    <button class="btn" type="submit">Masuk</button>
  </form>
</main>
</body>
</html>
