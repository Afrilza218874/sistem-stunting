<?php
/**
 * REST JSON API Endpoint untuk Aplikasi Mobile Flutter (SiTumbuh)
 * Terhubung ke TiDB Cloud yang sama dengan web melalui Vercel PHP.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Auth-Token');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function json_response(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

set_exception_handler(function (Throwable $e): void {
    json_response([
        'ok' => false,
        'message' => 'Terjadi kesalahan server: ' . $e->getMessage(),
    ], 500);
});

require_once __DIR__ . '/includes/antropometri.php';

function get_mobile_db(): mysqli {
    static $loaded = false;
    global $conn, $host, $password, $database;
    if (!$loaded) {
        require_once __DIR__ . '/config/database.php';
        $loaded = true;
    }
    return $conn;
}

function read_json_input(): array {
    $raw = file_get_contents('php://input');
    $decoded = [];
    if (is_string($raw) && trim($raw) !== '') {
        $parsed = json_decode($raw, true);
        if (is_array($parsed)) {
            $decoded = $parsed;
        }
    }
    return array_merge($_POST, $decoded);
}

function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode(string $data): string|false {
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function get_mobile_secret(): string {
    $envSecret = getenv('APP_SECRET');
    if (is_string($envSecret) && $envSecret !== '') {
        return $envSecret;
    }
    $dbHost = (string)(getenv('DB_HOST') ?: 'localhost');
    $dbName = (string)(getenv('DB_NAME') ?: (getenv('DB_DATABASE') ?: 'db_stunting'));
    $dbPass = (string)(getenv('DB_PASS') !== false ? getenv('DB_PASS') : (getenv('DB_PASSWORD') ?: ''));
    return hash('sha256', $dbHost . '|' . $dbName . '|' . $dbPass . '|situmbuh-mobile-api-v1');
}

function create_mobile_token(array $user): string {
    $payload = [
        'uid' => (int)$user['id'],
        'username' => (string)$user['username'],
        'role' => (string)$user['role'],
        'exp' => time() + (7 * 86400),
    ];
    $encoded = base64url_encode(json_encode($payload));
    $sig = hash_hmac('sha256', $encoded, get_mobile_secret());
    return $encoded . '.' . $sig;
}

function extract_bearer_token(): ?string {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($auth === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strtolower((string)$k) === 'authorization') {
                $auth = (string)$v;
                break;
            }
            if (strtolower((string)$k) === 'x-auth-token' && $auth === '') {
                return trim((string)$v);
            }
        }
    }
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    $xToken = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
    return $xToken !== '' ? trim($xToken) : null;
}

function require_mobile_petugas(mysqli $conn): array {
    $token = extract_bearer_token();
    if (!$token || !str_contains($token, '.')) {
        json_response(['ok' => false, 'message' => 'Sesi petugas belum login atau token tidak ditemukan.'], 401);
    }

    [$encoded, $sig] = explode('.', $token, 2);
    $expectedSig = hash_hmac('sha256', $encoded, get_mobile_secret());
    if (!hash_equals($expectedSig, $sig)) {
        json_response(['ok' => false, 'message' => 'Token login tidak valid. Silakan login ulang.'], 401);
    }

    $decodedRaw = base64url_decode($encoded);
    $payload = $decodedRaw ? json_decode($decodedRaw, true) : null;
    if (!is_array($payload) || empty($payload['uid']) || ($payload['exp'] ?? 0) < time()) {
        json_response(['ok' => false, 'message' => 'Sesi login telah berakhir. Silakan masuk kembali.'], 401);
    }

    $uid = (int)$payload['uid'];
    $stmt = $conn->prepare("SELECT id, nama, username, role FROM users WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();

    if (!$user || !in_array($user['role'], ['admin', 'petugas'], true)) {
        json_response(['ok' => false, 'message' => 'Akses ditolak. Akun tidak memiliki izin petugas/admin.'], 403);
    }

    return $user;
}

function build_pemeriksaan_detail(array $row, string $jk): array {
    $umur = (int)$row['umur_bulan'];
    $tinggi = (float)$row['tinggi_cm'];
    $berat = (float)$row['berat_kg'];
    $jenis = $row['jenis_pengukuran'] === 'PB' ? 'PB' : 'TB';
    $zTbu = (float)($row['zscore_tbu'] ?? 0);
    $zBbu = (float)($row['zscore_bbu'] ?? 0);

    $penjelasanTbu = format_penjelasan_tbu($zTbu, $tinggi, $umur, $jk, $jenis);
    $penjelasanBbu = format_penjelasan_bbu($zBbu, $berat, $umur, $jk);
    $ref = get_referensi_antropometri($umur, $jk);

    return [
        'id' => (int)$row['id'],
        'anak_id' => (int)$row['anak_id'],
        'tanggal_periksa' => $row['tanggal_periksa'],
        'umur_bulan' => $umur,
        'berat_kg' => round($berat, 2),
        'tinggi_cm' => round($tinggi, 1),
        'jenis_pengukuran' => $jenis,
        'zscore_tbu' => round($zTbu, 2),
        'status_tbu' => $row['status_tbu'],
        'zscore_bbu' => round($zBbu, 2),
        'status_bbu' => $row['status_bbu'],
        'catatan' => $row['catatan'] ?? null,
        'nama_petugas' => $row['nama_petugas'] ?? 'Petugas Posyandu',
        'penjelasan_tbu' => $penjelasanTbu,
        'penjelasan_bbu' => $penjelasanBbu,
        'referensi' => $ref,
    ];
}

$action = trim((string)($_GET['action'] ?? ($_POST['action'] ?? 'info')));
$today = date('Y-m-d');

if ($action !== 'hitung') {
    $conn = get_mobile_db();
}

switch ($action) {
    case 'info':
    case 'health':
        $resAnak = $conn->query("SELECT COUNT(*) AS total FROM anak");
        $resPeriksa = $conn->query("SELECT COUNT(*) AS total FROM pemeriksaan");
        $totalAnak = $resAnak ? (int)$resAnak->fetch_assoc()['total'] : 0;
        $totalPeriksa = $resPeriksa ? (int)$resPeriksa->fetch_assoc()['total'] : 0;

        json_response([
            'ok' => true,
            'app' => 'SiTumbuh Mobile API',
            'database_connected' => true,
            'server_time' => date('c'),
            'stats' => [
                'total_anak' => $totalAnak,
                'total_pemeriksaan' => $totalPeriksa,
            ],
            'endpoints' => [
                'health' => '?action=info',
                'cari_anak' => '?action=cari_anak&q={nama_atau_nik}',
                'detail_anak' => '?action=detail_anak&id={anak_id}',
                'hitung' => '?action=hitung (POST JSON)',
                'login' => '?action=login (POST JSON)',
                'daftar_anak' => '?action=daftar_anak (Bearer Token)',
                'tambah_anak' => '?action=tambah_anak (POST JSON + Bearer Token)',
                'tambah_pemeriksaan' => '?action=tambah_pemeriksaan (POST JSON + Bearer Token)',
            ],
        ]);
        break;

    case 'cari_anak':
        $q = trim((string)($_GET['q'] ?? ($_GET['cari'] ?? '')));

        $baseSql = "
            SELECT a.id, a.nama, a.nik, a.tanggal_lahir, a.jenis_kelamin, a.nama_ibu, a.nama_ayah, a.alamat,
                   p.tanggal_periksa, p.tinggi_cm, p.berat_kg, p.umur_bulan, p.status_tbu, p.zscore_tbu, p.status_bbu
            FROM anak a
            LEFT JOIN (
                SELECT p1.*
                FROM pemeriksaan p1
                INNER JOIN (
                    SELECT anak_id, MAX(tanggal_periksa) AS max_tgl, MAX(id) AS max_id
                    FROM pemeriksaan
                    GROUP BY anak_id
                ) p2 ON p1.anak_id = p2.anak_id AND p1.tanggal_periksa = p2.max_tgl AND p1.id = p2.max_id
            ) p ON a.id = p.anak_id
        ";

        if ($q !== '') {
            $sql = $baseSql . "
                WHERE LOWER(a.nama) LIKE LOWER(?) OR a.nik = ? OR LOWER(a.nama_ibu) LIKE LOWER(?)
                ORDER BY (CASE WHEN LOWER(a.nama) = LOWER(?) THEN 1 ELSE 2 END), a.nama ASC
                LIMIT 20
            ";
            $stmt = $conn->prepare($sql);
            $likeQ = "%{$q}%";
            $stmt->bind_param("ssss", $likeQ, $q, $likeQ, $q);
            $stmt->execute();
            $res = $stmt->get_result();
        } else {
            $sql = $baseSql . " ORDER BY a.created_at DESC, a.nama ASC LIMIT 15";
            $res = $conn->query($sql);
        }

        $items = [];
        while ($row = $res->fetch_assoc()) {
            $items[] = [
                'id' => (int)$row['id'],
                'nama' => $row['nama'],
                'nik' => $row['nik'],
                'tanggal_lahir' => $row['tanggal_lahir'],
                'usia_sekarang' => format_umur($row['tanggal_lahir'], $today),
                'umur_bulan_sekarang' => hitung_umur_bulan($row['tanggal_lahir'], $today),
                'jenis_kelamin' => $row['jenis_kelamin'],
                'nama_ibu' => $row['nama_ibu'],
                'nama_ayah' => $row['nama_ayah'],
                'alamat' => $row['alamat'],
                'pemeriksaan_terakhir' => $row['tanggal_periksa'] ? [
                    'tanggal_periksa' => $row['tanggal_periksa'],
                    'tinggi_cm' => round((float)$row['tinggi_cm'], 1),
                    'berat_kg' => round((float)$row['berat_kg'], 2),
                    'umur_bulan' => (int)$row['umur_bulan'],
                    'status_tbu' => $row['status_tbu'],
                    'zscore_tbu' => round((float)$row['zscore_tbu'], 2),
                    'status_bbu' => $row['status_bbu'],
                ] : null,
            ];
        }

        json_response([
            'ok' => true,
            'query' => $q,
            'total' => count($items),
            'data' => $items,
        ]);
        break;

    case 'detail_anak':
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            json_response(['ok' => false, 'message' => 'Parameter id anak wajib valid.'], 400);
        }

        $stmt = $conn->prepare("SELECT id, nama, nik, tanggal_lahir, jenis_kelamin, nama_ibu, nama_ayah, alamat, no_hp FROM anak WHERE id = ? LIMIT 1");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $anak = $stmt->get_result()->fetch_assoc();

        if (!$anak) {
            json_response(['ok' => false, 'message' => 'Data balita tidak ditemukan.'], 404);
        }

        $stmtP = $conn->prepare(
            "SELECT p.*, u.nama AS nama_petugas
             FROM pemeriksaan p
             LEFT JOIN users u ON p.petugas_id = u.id
             WHERE p.anak_id = ?
             ORDER BY p.tanggal_periksa DESC, p.id DESC"
        );
        $stmtP->bind_param("i", $id);
        $stmtP->execute();
        $resP = $stmtP->get_result();

        $riwayat = [];
        while ($row = $resP->fetch_assoc()) {
            $riwayat[] = build_pemeriksaan_detail($row, $anak['jenis_kelamin']);
        }

        $umurSekarang = hitung_umur_bulan($anak['tanggal_lahir'], $today);

        json_response([
            'ok' => true,
            'anak' => [
                'id' => (int)$anak['id'],
                'nama' => $anak['nama'],
                'nik' => $anak['nik'],
                'tanggal_lahir' => $anak['tanggal_lahir'],
                'usia_sekarang' => format_umur($anak['tanggal_lahir'], $today),
                'umur_bulan_sekarang' => $umurSekarang,
                'jenis_kelamin' => $anak['jenis_kelamin'],
                'nama_ibu' => $anak['nama_ibu'],
                'nama_ayah' => $anak['nama_ayah'],
                'alamat' => $anak['alamat'],
                'no_hp' => $anak['no_hp'],
                'referensi_sekarang' => get_referensi_antropometri($umurSekarang, $anak['jenis_kelamin']),
            ],
            'terakhir' => $riwayat[0] ?? null,
            'riwayat' => $riwayat,
        ]);
        break;

    case 'hitung':
        $input = read_json_input();
        $jk = (($input['jk'] ?? 'L') === 'P') ? 'P' : 'L';
        $modeUmur = ($input['mode_umur'] ?? 'manual') === 'tgl' ? 'tgl' : 'manual';
        $tglLahir = trim((string)($input['tgl_lahir'] ?? ''));
        $tglUkur = trim((string)($input['tgl_ukur'] ?? $today));
        $umurManual = (int)($input['umur_bulan'] ?? 12);
        $tinggiCm = (float)str_replace(',', '.', (string)($input['tinggi_cm'] ?? 0));
        $beratKg = (float)str_replace(',', '.', (string)($input['berat_kg'] ?? 0));
        $jenisUkur = (($input['jenis_ukur'] ?? 'TB') === 'PB') ? 'PB' : 'TB';

        if ($modeUmur === 'tgl') {
            if ($tglLahir === '') {
                json_response(['ok' => false, 'message' => 'Tanggal lahir balita wajib diisi.'], 400);
            }
            $umurBulan = hitung_umur_bulan($tglLahir, $tglUkur !== '' ? $tglUkur : $today);
        } else {
            $umurBulan = max(0, min(60, $umurManual));
        }

        if ($tinggiCm < 35 || $tinggiCm > 140) {
            json_response(['ok' => false, 'message' => 'Tinggi/panjang badan harus antara 35 - 140 cm.'], 400);
        }
        if ($beratKg < 1 || $beratKg > 40) {
            json_response(['ok' => false, 'message' => 'Berat badan harus antara 1 - 40 kg.'], 400);
        }

        $resTbu = hitung_zscore_tbu($umurBulan, $tinggiCm, $jk, $jenisUkur);
        $resBbu = hitung_zscore_bbu($umurBulan, $beratKg, $jk);
        $penjelasanTbu = format_penjelasan_tbu((float)$resTbu['zscore'], $tinggiCm, $umurBulan, $jk, $jenisUkur);
        $penjelasanBbu = format_penjelasan_bbu((float)$resBbu['zscore'], $beratKg, $umurBulan, $jk);
        $referensi = get_referensi_antropometri($umurBulan, $jk);

        json_response([
            'ok' => true,
            'input' => [
                'jk' => $jk,
                'umur_bulan' => $umurBulan,
                'tinggi_cm' => round($tinggiCm, 1),
                'berat_kg' => round($beratKg, 2),
                'jenis_ukur' => $jenisUkur,
            ],
            'tbu' => $resTbu,
            'bbu' => $resBbu,
            'penjelasan_tbu' => $penjelasanTbu,
            'penjelasan_bbu' => $penjelasanBbu,
            'referensi' => $referensi,
        ]);
        break;

    case 'login':
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            json_response(['ok' => false, 'message' => 'Gunakan method POST untuk login.'], 405);
        }

        $input = read_json_input();
        $loginUsername = trim((string)($input['username'] ?? ''));
        $loginPassword = (string)($input['password'] ?? '');

        if ($loginUsername === '' || $loginPassword === '') {
            json_response(['ok' => false, 'message' => 'Username dan password wajib diisi.'], 400);
        }

        $stmt = $conn->prepare("SELECT id, nama, username, password, role FROM users WHERE username = ? LIMIT 1");
        $stmt->bind_param("s", $loginUsername);
        $stmt->execute();
        $loginUser = $stmt->get_result()->fetch_assoc();

        if (!$loginUser) {
            json_response(['ok' => false, 'message' => 'Akun petugas tidak ditemukan.'], 401);
        }
        if ($loginUser['role'] === 'orang_tua') {
            json_response(['ok' => false, 'message' => 'Orang tua tidak perlu login. Gunakan menu Cek Anak di halaman utama.'], 403);
        }
        if (!password_verify($loginPassword, $loginUser['password'])) {
            json_response(['ok' => false, 'message' => 'Password yang Anda masukkan salah.'], 401);
        }

        $token = create_mobile_token($loginUser);
        json_response([
            'ok' => true,
            'message' => 'Login petugas berhasil.',
            'token' => $token,
            'user' => [
                'id' => (int)$loginUser['id'],
                'nama' => $loginUser['nama'],
                'username' => $loginUser['username'],
                'role' => $loginUser['role'],
            ],
        ]);
        break;

    case 'daftar_anak':
        $authUser = require_mobile_petugas($conn);
        $q = trim((string)($_GET['q'] ?? ''));

        $statSql = "
            SELECT
                COUNT(DISTINCT a.id) AS total_diperiksa,
                SUM(CASE WHEN p.status_tbu = 'Sangat Pendek' THEN 1 ELSE 0 END) AS jml_sangat_pendek,
                SUM(CASE WHEN p.status_tbu = 'Pendek' THEN 1 ELSE 0 END) AS jml_pendek
            FROM anak a
            INNER JOIN (
                SELECT p1.*
                FROM pemeriksaan p1
                INNER JOIN (
                    SELECT anak_id, MAX(tanggal_periksa) AS max_tgl, MAX(id) AS max_id
                    FROM pemeriksaan
                    GROUP BY anak_id
                ) p2 ON p1.anak_id = p2.anak_id AND p1.tanggal_periksa = p2.max_tgl AND p1.id = p2.max_id
            ) p ON a.id = p.anak_id
        ";
        $statRow = $conn->query($statSql)?->fetch_assoc() ?: [];
        $totalDiperiksa = (int)($statRow['total_diperiksa'] ?? 0);
        $totalStunting = (int)($statRow['jml_sangat_pendek'] ?? 0) + (int)($statRow['jml_pendek'] ?? 0);
        $totalAnakAll = (int)($conn->query("SELECT COUNT(*) AS c FROM anak")?->fetch_assoc()['c'] ?? 0);
        $totalPeriksaAll = (int)($conn->query("SELECT COUNT(*) AS c FROM pemeriksaan")?->fetch_assoc()['c'] ?? 0);

        $sql = "
            SELECT a.*,
                (SELECT COUNT(*) FROM pemeriksaan p WHERE p.anak_id = a.id) AS total_periksa,
                (SELECT p.status_tbu FROM pemeriksaan p WHERE p.anak_id = a.id ORDER BY p.tanggal_periksa DESC, p.id DESC LIMIT 1) AS status_terakhir,
                (SELECT p.tanggal_periksa FROM pemeriksaan p WHERE p.anak_id = a.id ORDER BY p.tanggal_periksa DESC, p.id DESC LIMIT 1) AS tgl_periksa_terakhir
            FROM anak a
        ";
        if ($q !== '') {
            $sql .= " WHERE LOWER(a.nama) LIKE LOWER(?) OR a.nik = ? OR LOWER(a.nama_ibu) LIKE LOWER(?) ORDER BY a.nama ASC LIMIT 50";
            $stmt = $conn->prepare($sql);
            $likeQ = "%{$q}%";
            $stmt->bind_param("sss", $likeQ, $q, $likeQ);
            $stmt->execute();
            $res = $stmt->get_result();
        } else {
            $sql .= " ORDER BY a.nama ASC LIMIT 100";
            $res = $conn->query($sql);
        }

        $items = [];
        while ($row = $res->fetch_assoc()) {
            $items[] = [
                'id' => (int)$row['id'],
                'nama' => $row['nama'],
                'nik' => $row['nik'],
                'tanggal_lahir' => $row['tanggal_lahir'],
                'usia_sekarang' => format_umur($row['tanggal_lahir'], $today),
                'jenis_kelamin' => $row['jenis_kelamin'],
                'nama_ibu' => $row['nama_ibu'],
                'alamat' => $row['alamat'],
                'total_periksa' => (int)$row['total_periksa'],
                'status_terakhir' => $row['status_terakhir'],
                'tgl_periksa_terakhir' => $row['tgl_periksa_terakhir'],
            ];
        }

        json_response([
            'ok' => true,
            'petugas' => $authUser,
            'stats' => [
                'total_anak' => $totalAnakAll,
                'total_pemeriksaan' => $totalPeriksaAll,
                'total_diperiksa' => $totalDiperiksa,
                'total_stunting' => $totalStunting,
            ],
            'data' => $items,
        ]);
        break;

    case 'tambah_anak':
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            json_response(['ok' => false, 'message' => 'Gunakan method POST.'], 405);
        }
        require_mobile_petugas($conn);

        $input = read_json_input();
        $nama = trim((string)($input['nama'] ?? ''));
        $nik = trim((string)($input['nik'] ?? ''));
        $tanggalLahir = trim((string)($input['tanggal_lahir'] ?? ''));
        $jk = trim((string)($input['jenis_kelamin'] ?? ''));
        $namaIbu = trim((string)($input['nama_ibu'] ?? ''));
        $namaAyah = trim((string)($input['nama_ayah'] ?? ''));
        $alamat = trim((string)($input['alamat'] ?? ''));
        $noHp = trim((string)($input['no_hp'] ?? ''));

        if ($nama === '' || $tanggalLahir === '' || !in_array($jk, ['L', 'P'], true)) {
            json_response(['ok' => false, 'message' => 'Nama, tanggal lahir, dan jenis kelamin (L/P) wajib diisi.'], 400);
        }
        if ($tanggalLahir > $today) {
            json_response(['ok' => false, 'message' => 'Tanggal lahir tidak boleh melebihi hari ini.'], 400);
        }

        $nikVal = $nik !== '' ? $nik : null;
        $ibuVal = $namaIbu !== '' ? $namaIbu : null;
        $ayahVal = $namaAyah !== '' ? $namaAyah : null;
        $alamatVal = $alamat !== '' ? $alamat : null;
        $hpVal = $noHp !== '' ? $noHp : null;

        $stmt = $conn->prepare(
            "INSERT INTO anak (nama, nik, tanggal_lahir, jenis_kelamin, nama_ibu, nama_ayah, alamat, no_hp)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param("ssssssss", $nama, $nikVal, $tanggalLahir, $jk, $ibuVal, $ayahVal, $alamatVal, $hpVal);

        if (!$stmt->execute()) {
            json_response(['ok' => false, 'message' => 'Gagal menyimpan data balita: ' . $stmt->error], 500);
        }

        $newId = (int)$conn->insert_id;
        json_response([
            'ok' => true,
            'message' => 'Data balita baru berhasil disimpan.',
            'anak' => [
                'id' => $newId,
                'nama' => $nama,
                'nik' => $nikVal,
                'tanggal_lahir' => $tanggalLahir,
                'usia_sekarang' => format_umur($tanggalLahir, $today),
                'jenis_kelamin' => $jk,
                'nama_ibu' => $ibuVal,
                'alamat' => $alamatVal,
            ],
        ], 201);
        break;

    case 'tambah_pemeriksaan':
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            json_response(['ok' => false, 'message' => 'Gunakan method POST.'], 405);
        }
        $authUser = require_mobile_petugas($conn);

        $input = read_json_input();
        $anakId = (int)($input['anak_id'] ?? 0);
        $tanggalPeriksa = trim((string)($input['tanggal_periksa'] ?? $today));
        $tinggiCm = (float)str_replace(',', '.', (string)($input['tinggi_cm'] ?? 0));
        $beratKg = (float)str_replace(',', '.', (string)($input['berat_kg'] ?? 0));
        $jenisPengukuran = (($input['jenis_pengukuran'] ?? 'TB') === 'PB') ? 'PB' : 'TB';
        $catatan = trim((string)($input['catatan'] ?? ''));

        if ($anakId <= 0) {
            json_response(['ok' => false, 'message' => 'Balita harus dipilih.'], 400);
        }
        if ($tanggalPeriksa === '' || $tanggalPeriksa > $today) {
            json_response(['ok' => false, 'message' => 'Tanggal pemeriksaan tidak valid atau melebihi hari ini.'], 400);
        }
        if ($tinggiCm < 35 || $tinggiCm > 140) {
            json_response(['ok' => false, 'message' => 'Tinggi/panjang badan harus antara 35 - 140 cm.'], 400);
        }
        if ($beratKg < 1 || $beratKg > 40) {
            json_response(['ok' => false, 'message' => 'Berat badan harus antara 1 - 40 kg.'], 400);
        }

        $stmtA = $conn->prepare("SELECT id, nama, tanggal_lahir, jenis_kelamin FROM anak WHERE id = ? LIMIT 1");
        $stmtA->bind_param("i", $anakId);
        $stmtA->execute();
        $anak = $stmtA->get_result()->fetch_assoc();

        if (!$anak) {
            json_response(['ok' => false, 'message' => 'Data balita tidak ditemukan.'], 404);
        }

        $umurBulan = hitung_umur_bulan($anak['tanggal_lahir'], $tanggalPeriksa);
        $resTbu = hitung_zscore_tbu($umurBulan, $tinggiCm, $anak['jenis_kelamin'], $jenisPengukuran);
        $resBbu = hitung_zscore_bbu($umurBulan, $beratKg, $anak['jenis_kelamin']);

        $zscoreTbu = (float)$resTbu['zscore'];
        $statusTbu = (string)$resTbu['status'];
        $zscoreBbu = (float)$resBbu['zscore'];
        $statusBbu = (string)$resBbu['status'];
        $catatanVal = $catatan !== '' ? $catatan : null;
        $petugasId = (int)$authUser['id'];

        $stmtIns = $conn->prepare(
            "INSERT INTO pemeriksaan
             (anak_id, tanggal_periksa, berat_kg, tinggi_cm, jenis_pengukuran, umur_bulan, zscore_tbu, status_tbu, zscore_bbu, status_bbu, catatan, petugas_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmtIns->bind_param(
            "isddsidsdssi",
            $anakId,
            $tanggalPeriksa,
            $beratKg,
            $tinggiCm,
            $jenisPengukuran,
            $umurBulan,
            $zscoreTbu,
            $statusTbu,
            $zscoreBbu,
            $statusBbu,
            $catatanVal,
            $petugasId
        );

        if (!$stmtIns->execute()) {
            json_response(['ok' => false, 'message' => 'Gagal menyimpan pemeriksaan: ' . $stmtIns->error], 500);
        }

        $newPeriksaId = (int)$conn->insert_id;
        $savedRow = [
            'id' => $newPeriksaId,
            'anak_id' => $anakId,
            'tanggal_periksa' => $tanggalPeriksa,
            'umur_bulan' => $umurBulan,
            'berat_kg' => $beratKg,
            'tinggi_cm' => $tinggiCm,
            'jenis_pengukuran' => $jenisPengukuran,
            'zscore_tbu' => $zscoreTbu,
            'status_tbu' => $statusTbu,
            'zscore_bbu' => $zscoreBbu,
            'status_bbu' => $statusBbu,
            'catatan' => $catatanVal,
            'nama_petugas' => $authUser['nama'],
        ];

        json_response([
            'ok' => true,
            'message' => 'Hasil pemeriksaan berhasil disimpan.',
            'pemeriksaan' => build_pemeriksaan_detail($savedRow, $anak['jenis_kelamin']),
        ], 201);
        break;

    default:
        json_response(['ok' => false, 'message' => 'Action API tidak dikenali.'], 404);
}
