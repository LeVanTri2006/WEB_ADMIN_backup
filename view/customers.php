<?php
$pageTitle = "Quản Lý Khách Hàng";
$activePage = "customers";

$tiers = ["standard" => "Thường", "silver" => "Bạc", "gold" => "Vàng", "platinum" => "Kim Cương"];
$tierColors = [
    "standard" => "bg-gray-100 text-gray-700",
    "silver"   => "bg-slate-200 text-slate-800",
    "gold"     => "bg-yellow-100 text-yellow-700",
    "platinum" => "bg-purple-100 text-purple-700",
];

/**
 * Phân hạng thành viên theo tổng chi tiêu (VNĐ) đã thanh toán:
 *   0         – < 2,000,000  : standard (Thường)
 *   2,000,000 – < 5,000,000  : silver   (Bạc)
 *   5,000,000 – < 10,000,000 : gold     (Vàng)
 *  >= 10,000,000             : platinum (Kim Cương)
 */
function tinhHang(int $tong): string {
    if ($tong >= 10_000_000) return 'platinum';
    if ($tong >=  5_000_000) return 'gold';
    if ($tong >=  2_000_000) return 'silver';
    return 'standard';
}

include_once "../model/connect_db.php";

$customers = [];
try {
    $conn = connectdb();

    // Lấy tổng chi tiêu CHỈ từ hoá đơn đã thanh toán (không tính đơn huỷ)
    $sql = "
        SELECT
            k.uid_firebase,
            k.ho_ten,
            k.email,
            k.so_dien_thoai,
            k.hang_thanh_vien,
            k.ngay_dang_ky,
            COUNT(CASE
                WHEN h.trang_thai_don NOT IN ('huy','da_huy')
                     AND h.trang_thai_thanh_toan = 'da_thanh_toan'
                THEN h.id_hoa_don END) AS so_don_hang,
            COALESCE(SUM(CASE
                WHEN h.trang_thai_don NOT IN ('huy','da_huy')
                     AND h.trang_thai_thanh_toan = 'da_thanh_toan'
                THEN h.tong_tien ELSE 0 END), 0) AS tong_chi_tieu
        FROM khach_hang k
        LEFT JOIN hoa_don h ON k.uid_firebase = h.ma_nguoi_dung
        GROUP BY k.uid_firebase, k.ho_ten, k.email, k.so_dien_thoai, k.hang_thanh_vien, k.ngay_dang_ky
        ORDER BY tong_chi_tieu DESC
    ";
    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Chuẩn bị câu UPDATE hạng
    $upStmt = $conn->prepare(
        "UPDATE khach_hang SET hang_thanh_vien = :hang WHERE uid_firebase = :uid"
    );

    foreach ($result as $row) {
        $tongChiTieu = (int)$row['tong_chi_tieu'];
        $hangDung    = tinhHang($tongChiTieu);

        // Tự động cập nhật hạng vào DB nếu khác hiện tại
        if ($row['hang_thanh_vien'] !== $hangDung) {
            $upStmt->execute([':hang' => $hangDung, ':uid' => $row['uid_firebase']]);
        }

        $customers[] = [
            $row['uid_firebase'],
            $row['ho_ten'] ?: 'Chưa cập nhật',
            $row['email'],
            $row['so_dien_thoai'] ?: 'Chưa cập nhật',
            $row['ngay_dang_ky'],
            (int)$row['so_don_hang'],
            $tongChiTieu,
            $hangDung,   // dùng hạng vừa tính, không dùng giá trị cũ trong DB
        ];
    }
} catch (Exception $e) {
    error_log('customers.php error: ' . $e->getMessage());
}

// Đếm KPI theo hạng thực tế
$kpiCount = ['standard' => 0, 'silver' => 0, 'gold' => 0, 'platinum' => 0];
$thisMonth = date('Y-m');
$newThisMonth = 0;
foreach ($customers as $c) {
    $kpiCount[$c[7]] = ($kpiCount[$c[7]] ?? 0) + 1;
    if (substr($c[4], 0, 7) === $thisMonth) $newThisMonth++;
}

?>
<?php include '_head.php'; ?>
<body class="bg-gray-50" x-data="{
    filterTier: 'all',
    searchQuery: '',
    showModal: false,
    editCustomer: null
}">

<?php include '_sidebar.php'; ?>

<main class="ml-64 min-h-screen">
    <header class="sticky top-0 z-40 bg-white border-b border-gray-200 px-6 py-4 flex items-center justify-between">
        <div>
            <h1 class="text-xl font-extrabold text-gray-900">🧑‍🤝‍🧑 Quản Lý Khách Hàng</h1>
            <p class="text-sm text-gray-500">Dữ liệu người dùng được đồng bộ từ Firebase</p>
        </div>
    </header>

    <div class="p-6 space-y-6 fade-up">

        <!-- KPI Cards -->
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
            <?php
            $kpiCustomers = [
                ["Tổng Khách Hàng", "all",      count($customers),        "gradient-primary"],
                ["Hạng Kim Cương",  "platinum", $kpiCount['platinum'],    "gradient-purple"],
                ["Hạng Vàng",       "gold",     $kpiCount['gold'],        "gradient-gold"],
                ["Hạng Bạc",        "silver",   $kpiCount['silver'],      "gradient-blue"],
                ["Khách Mới (Tháng)","all",     $newThisMonth,            "gradient-teal"],
            ];
            foreach($kpiCustomers as [$label, $key, $cnt, $grad]): ?>
            <button @click="filterTier='<?= $key === 'all' ? 'all' : $key ?>'"
                    :class="filterTier==='<?= $key ?>' ? 'ring-2 ring-orange-400' : 'hover:shadow-md'"
                    class="<?= $grad ?> rounded-2xl p-4 text-white text-center transition-all cursor-pointer">
                <div class="text-2xl font-extrabold"><?= $cnt ?></div>
                <div class="text-xs opacity-80 mt-1"><?= $label ?></div>
            </button>
            <?php endforeach; ?>
        </div>

        <!-- Filters & Search -->
        <div class="bg-white rounded-2xl border border-gray-100 p-4 flex flex-col md:flex-row gap-4 items-center justify-between">
            <div class="flex gap-2 flex-wrap">
                <button @click="filterTier='all'" :class="filterTier==='all'?'bg-orange-500 text-white':'bg-gray-100 text-gray-700'"
                        class="px-4 py-2 rounded-xl text-sm font-medium transition">Tất cả</button>
                <?php foreach($tiers as $tKey => $tLabel): ?>
                <button @click="filterTier='<?= $tKey ?>'" :class="filterTier==='<?= $tKey ?>'?'bg-orange-500 text-white':'bg-gray-100 text-gray-700 hover:bg-gray-200'"
                        class="px-4 py-2 rounded-xl text-sm font-medium transition"><?= $tLabel ?></button>
                <?php endforeach; ?>
            </div>
            <div class="ml-auto w-full md:w-auto">
                <input type="text" x-model="searchQuery" placeholder="Tìm theo tên, SĐT..."
                       class="px-4 py-2 border border-gray-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-400 w-full md:w-64">
            </div>
        </div>

        <!-- Customers Table -->
        <div class="bg-white rounded-2xl border border-gray-100 overflow-hidden shadow-sm">
            <table class="w-full">
                <thead class="bg-gray-50 border-b border-gray-100">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Khách Hàng</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Liên Hệ</th>
                        <th class="px-6 py-3 text-center text-xs font-semibold text-gray-500 uppercase">Đăng Ký</th>
                        <th class="px-6 py-3 text-center text-xs font-semibold text-gray-500 uppercase">Đơn Hàng</th>
                        <th class="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase">Tổng Chi Tiêu</th>
                        <th class="px-6 py-3 text-center text-xs font-semibold text-gray-500 uppercase">Hạng</th>
                        <th class="px-6 py-3 text-center text-xs font-semibold text-gray-500 uppercase">Thao Tác</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    <?php foreach($customers as [$id, $name, $email, $phone, $regDate, $orders, $spent, $tier]):
                        $initials = implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(explode(' ', $name), -2)));
                        $gradients = ["gradient-primary", "gradient-blue", "gradient-green", "gradient-purple", "gradient-teal"];
                        $grad = $gradients[crc32($name) % 5];
                    ?>
                    <tr class="trow transition-colors hover:bg-gray-50" 
                        x-show="(filterTier === 'all' || filterTier === '<?= $tier ?>') && 
                                ('<?= strtolower($name . ' ' . $phone) ?>'.includes(searchQuery.toLowerCase()))">
                        <td class="px-6 py-4">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-full <?= $grad ?> flex items-center justify-center text-white font-bold text-sm flex-shrink-0 shadow-sm">
                                    <?= $initials ?>
                                </div>
                                <div>
                                    <p class="font-semibold text-gray-900"><?= $name ?></p>
                                    <p class="text-xs text-gray-400" title="<?= $id ?>">ID: <?= substr($id, 0, 8) ?>...</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-6 py-4">
                            <p class="text-sm font-medium text-gray-700"><?= $phone ?></p>
                            <p class="text-xs text-gray-400"><?= $email ?></p>
                        </td>
                        <td class="px-6 py-4 text-center text-sm text-gray-600">
                            <?= date('d/m/Y', strtotime($regDate)) ?>
                        </td>
                        <td class="px-6 py-4 text-center">
                            <span class="inline-flex items-center justify-center bg-gray-100 text-gray-700 px-2.5 py-1 rounded-lg text-xs font-bold">
                                <?= $orders ?> đơn
                            </span>
                        </td>
                        <td class="px-6 py-4 text-right font-semibold text-orange-600">
                            <?= number_format($spent, 0, ',', '.') ?> ₫
                        </td>
                        <td class="px-6 py-4 text-center">
                            <?php
                            $icons = ['standard'=>'⭐','silver'=>'🥈','gold'=>'🥇','platinum'=>'💎'];
                            $thresholds = ['standard'=>'0đ','silver'=>'2 triệu','gold'=>'5 triệu','platinum'=>'10 triệu'];
                            ?>
                            <span class="badge <?= $tierColors[$tier] ?> shadow-sm" title="Từ <?= $thresholds[$tier] ?>">
                                <?= $icons[$tier] ?> <?= $tiers[$tier] ?>
                            </span>
                        </td>
                        <td class="px-6 py-4 text-center">
                            <div class="flex items-center justify-center gap-1">
                                <button @click="showModal=true; editCustomer={name:'<?= $name ?>', phone:'<?= $phone ?>', email:'<?= $email ?>', tier:'<?= $tier ?>'}"
                                        class="px-2.5 py-1.5 bg-blue-50 text-blue-600 rounded-lg text-xs font-medium hover:bg-blue-100 transition" title="Sửa">✏️</button>
                                <button class="px-2.5 py-1.5 bg-red-50 text-red-600 rounded-lg text-xs font-medium hover:bg-red-100 transition" title="Khóa/Xóa">🗑️</button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    </div>
</main>

<!-- Edit Customer Modal (Chỉ cập nhật hạng / thông tin ngoài Auth) -->
<div x-show="showModal" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm transition-opacity">
    <div @click.away="showModal=false" class="bg-white rounded-2xl shadow-2xl w-full max-w-lg mx-4 overflow-hidden" 
         x-transition:enter="transition ease-out duration-300"
         x-transition:enter-start="opacity-0 translate-y-4"
         x-transition:enter-end="opacity-100 translate-y-0">
        <div class="flex items-center justify-between px-6 py-4 border-b bg-gray-50">
            <h2 class="text-lg font-bold text-gray-800">📋 Chi Tiết & Phân Hạng Khách Hàng</h2>
            <button @click="showModal=false" class="text-gray-400 hover:text-gray-700 text-2xl leading-none">&times;</button>
        </div>
        <div class="p-6 space-y-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Họ và tên (Từ Firebase)</label>
                <input type="text" :value="editCustomer?.name||''" disabled
                       class="w-full px-4 py-3 bg-gray-50 border border-gray-200 text-gray-500 rounded-xl cursor-not-allowed">
            </div>
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Email (Từ Firebase)</label>
                    <input type="email" :value="editCustomer?.email||''" disabled
                           class="w-full px-4 py-3 bg-gray-50 border border-gray-200 text-gray-500 rounded-xl cursor-not-allowed">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Số điện thoại</label>
                    <input type="tel" :value="editCustomer?.phone||''" disabled
                           class="w-full px-4 py-3 bg-gray-50 border border-gray-200 text-gray-500 rounded-xl cursor-not-allowed">
                </div>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Hạng thành viên (Admin cấu hình)</label>
                <select class="w-full px-4 py-3 border border-gray-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-orange-400 transition-shadow">
                    <?php foreach($tiers as $k => $v): ?>
                        <option value="<?= $k ?>" x-bind:selected="editCustomer?.tier === '<?= $k ?>'"><?= $v ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="text-xs text-gray-400 mt-2">* Thông tin cá nhân được quản lý bảo mật trên Firebase. Quản trị viên chỉ có thể cập nhật Hạng thành viên của khách.</p>
            </div>
        </div>
        <div class="flex gap-3 px-6 py-4 border-t bg-gray-50">
            <button @click="showModal=false" class="flex-1 py-3 border border-gray-300 rounded-xl text-sm font-medium text-gray-700 hover:bg-gray-100 transition">Đóng</button>
            <button @click="showModal=false" class="flex-1 py-3 gradient-primary text-white rounded-xl text-sm font-semibold hover:opacity-90 shadow-md transition">
                Lưu Thay Đổi Hạng
            </button>
        </div>
    </div>
</div>

</body>
</html>
