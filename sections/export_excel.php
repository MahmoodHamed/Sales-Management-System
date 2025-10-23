<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
require_once '../includes/config.php';
require_once '../includes/db.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: ../index.php');
    exit;
}

$conn = dbConnect();

function formatNumber($number) {
    return number_format($number, 0, '.', ',');
}


$type_names = [
    'direct' => 'مبيعات مباشرة',
    'return' => 'رواجع',
    'online' => 'مبيعات أونلاين',
    'wholesale' => 'مبيعات جملة',
    'delivery' => 'طلبات توصيل'
];


function cleanForCSV($str) {
    if (is_null($str)) return '""';
    $str = preg_replace('/[\x00-\x1F\x7F]/', '', $str);
    $str = str_replace('"', '""', $str);
    return '"' . $str . '"';
}

$start_date = $_GET['start_date'] ?? date('Y-m-d', strtotime('-30 days'));
$end_date = $_GET['end_date'] ?? date('Y-m-d');
$filter_type = $_GET['filter_type'] ?? 'all';

// جلب المبيعات
$sales = [];
$result = $conn->query("
    SELECT * FROM sales 
    WHERE DATE(date) BETWEEN '$start_date' AND '$end_date'
    " . ($filter_type !== 'all' ? "AND type = '$filter_type'" : "")
);
while ($row = $result->fetch_assoc()) {
    $sales[] = $row;
}
$result->close();

// جلب المنتجات مع الاسم
$items_by_barcode = [];
$result = $conn->query("SELECT barcode, name, wholesale_price FROM items");
while ($row = $result->fetch_assoc()) {
    $items_by_barcode[$row['barcode']] = [
        'name' => $row['name'],
        'wholesale_price' => $row['wholesale_price']
    ];
}
$result->close();

// جلب المرتجعات

$returns = [];
$filtered_returns = [];
$result = $conn->query("SELECT * FROM returns WHERE DATE(date) BETWEEN '$start_date' AND '$end_date'");
while ($row = $result->fetch_assoc()) {
    $returns[] = $row;
}
$result->close();

// جلب عناصر كل راجع وربطها مع كل سجل
foreach ($returns as $return) {
    $return_id = $return['id'];
    $items_stmt = $conn->prepare("SELECT r.*, i.name FROM return_items r LEFT JOIN items i ON r.barcode = i.barcode WHERE r.return_id = ?");
    $items_stmt->bind_param("s", $return_id);
    $items_stmt->execute();
    $items_result = $items_stmt->get_result();
    $return_items = [];
    while ($item = $items_result->fetch_assoc()) {
        $return_items[] = [
            'barcode' => $item['barcode'],
            'name' => $item['name'],
            'quantity' => $item['quantity'],
            'price' => $item['sale_price'],
        ];
    }
    $items_stmt->close();
    $return['items'] = $return_items;
    // فك ترميز بيانات التوصيل إن وجدت
    if (isset($return['delivery_fees']) && is_numeric($return['delivery_fees'])) {
        $return['delivery'] = [
            'total' => (float)$return['delivery_fees'],
            'baghdad' => 0,
            'province' => 0
        ];
    }
    $filtered_returns[] = $return;
}

// حساب تكلفة البضاعة لكل نوع مبيعات
$sales_by_type = [];
foreach ($sales as $sale) {
    $type = $sale['type'];
    if (!isset($sales_by_type[$type])) {
        $sales_by_type[$type] = ['count' => 0, 'amount' => 0, 'cost' => 0];
    }
    $sales_by_type[$type]['count'] += 1;
    $sales_by_type[$type]['amount'] += (float)$sale['total_price'];
    // حساب تكلفة البضاعة من sale_items
    $sale_id = $sale['id'];
    $cost = 0;
    $items_query = $conn->query("SELECT barcode, quantity FROM sale_items WHERE sale_id = '" . $conn->real_escape_string($sale_id) . "'");
    if ($items_query && $items_query->num_rows > 0) {
        while ($item_row = $items_query->fetch_assoc()) {
            $barcode = $item_row['barcode'];
            $qty = (int)$item_row['quantity'];
            $wholesale_price = isset($items_by_barcode[$barcode]) ? (float)$items_by_barcode[$barcode]['wholesale_price'] : 0;
            $cost += $wholesale_price * $qty;
        }
    }
    $sales_by_type[$type]['cost'] += $cost;
}

$total_sales = 0;
$total_items_sold = 0;
$total_returns = 0;
$total_returned_items = 0;

foreach ($sales as $sale) {
    $total_sales += (float)$sale['total_price'];
    $total_items_sold += (int)$sale['quantity'];
}

foreach ($returns as $return) {
    $total_returns += (float)$return['total_amount'];
    $total_returned_items += (int)$return['total_items'];
}

header('Content-Type: application/vnd.ms-excel');
header('Content-Disposition: attachment; filename=returns_report_' . $start_date . '_' . $end_date . '.xls');
header('Pragma: no-cache');
header('Expires: 0');

echo "<table border='1'>";
echo "<tr><th>الفترة</th><td>$start_date إلى $end_date</td></tr>";
echo "<tr><th>نوع التصفية</th><td>$filter_type</td></tr>";
echo "<tr><th>إجمالي المبيعات</th><td>" . formatNumber($total_sales) . "</td></tr>";
echo "<tr><th>عدد القطع المباعة</th><td>" . formatNumber($total_items_sold) . "</td></tr>";
echo "<tr><th>إجمالي المرتجعات</th><td>" . formatNumber($total_returns) . "</td></tr>";
echo "<tr><th>عدد القطع المرتجعة</th><td>" . formatNumber($total_returned_items) . "</td></tr>";
echo "</table>";
?>

<!DOCTYPE html>
<html dir="rtl">
<head>
    <meta charset="UTF-8">
    <style>
        table { border-collapse: collapse; width: 100%; direction: rtl; margin-bottom: 30px; }
        th, td { border: 1px solid black; padding: 8px; text-align: center; }
        th { background-color: #f2f2f2; }
        .warning { background-color: #fff3cd; }
        .total { font-weight: bold; }
        .report-header { text-align: center; margin-bottom: 20px; }
        .report-date { text-align: center; margin-bottom: 30px; color: #666; }
    </style>
</head>
<body>
    <div class="report-header">
        <h2>تقرير المبيعات والرواجع</h2>
    </div>
    <div class="report-date">
        الفترة من <?= $start_date ?> إلى <?= $end_date ?>
    </div>
    
    <!-- جدول المبيعات حسب النوع -->
    <h3>ملخص المبيعات حسب النوع</h3>
    <table>
        <thead>
            <tr>
                <th>نوع المبيعات</th>
                <th>عدد العمليات</th>
                <th>إجمالي المبيعات</th>
                <th>تكلفة البضاعة</th>
                <th>الربح الإجمالي</th>
                <th>النسبة من الإجمالي</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $total_amount = 0;
            $total_cost = 0;
            // احسب الإجمالي فقط للأنواع غير الرواجع
            foreach ($sales_by_type as $type => $data) {
                if ($type === 'return') continue;
                $total_amount += $data['amount'];
                $total_cost += $data['cost'];
            }
            foreach ($sales_by_type as $type => $data):
                if ($type === 'return') continue;
                $profit = $data['amount'] - $data['cost'];
                $percentage = ($total_amount > 0) ? ($data['amount'] / $total_amount) * 100 : 0;
            ?>
            <tr>
                <td><?= isset($type_names[$type]) ? $type_names[$type] : htmlspecialchars($type) ?></td>
                <td><?= formatNumber($data['count']) ?></td>
                <td><?= formatNumber($data['amount']) . ' د.ع' ?></td>
                <td><?= formatNumber($data['cost']) . ' د.ع' ?></td>
                <td><?= formatNumber($profit) . ' د.ع' ?></td>
                <td><?= number_format($percentage, 1) ?>%</td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr class="total">
                <td>المجموع الكلي</td>
                <td><?= formatNumber(array_sum(array_column($sales_by_type, 'count'))) ?></td>
                <td><?= formatNumber($total_amount) . ' د.ع' ?></td>
                <td><?= formatNumber($total_cost) . ' د.ع' ?></td>
                <td><?= formatNumber($total_amount - $total_cost) . ' د.ع' ?></td>
                <td>100%</td>
            </tr>
        </tfoot>
    </table>
    
    <!-- جدول تفاصيل الرواجع -->
    <h3>تفاصيل الرواجع</h3>
    <table>
        <thead>
            <tr>
                <th>التاريخ</th>
                <th>المنتجات</th>
                <th>عدد القطع</th>
                <th>تكلفة البضاعة</th>
                <th>الإجمالي</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $total_items = 0;
            $total_cost = 0;
            $total_amount = 0;
            foreach ($filtered_returns as $return): 
                $items_details = [];
                $items_count = 0;
                $items_wholesale_cost = 0;
                // حساب تفاصيل المنتجات
                if (isset($return['items']) && is_array($return['items'])) {
                    foreach ($return['items'] as $item) {
                        if (isset($item['barcode'], $item['quantity'])) {
                            $quantity = (int)$item['quantity'];
                            $items_count += $quantity;
                            $product_name = isset($items_by_barcode[$item['barcode']]) ? $items_by_barcode[$item['barcode']]['name'] : (isset($item['name']) ? $item['name'] : 'منتج غير معروف');
                            $wholesale_price = isset($items_by_barcode[$item['barcode']]) ? (float)$items_by_barcode[$item['barcode']]['wholesale_price'] : 0;
                            $sale_price = isset($item['price']) ? (float)$item['price'] : 0;
                            $items_details[] = $product_name . ' (' . $quantity . ' × ' . number_format($sale_price) . ' د.ع)';
                            $items_wholesale_cost += $quantity * $wholesale_price;
                        }
                    }
                }
                // استخدم الحقل الصحيح من قاعدة البيانات (total_amount)
                $grand_total = isset($return['total_amount']) ? (float)$return['total_amount'] : 0;
                // تحديث المجاميع
                $total_items += $items_count;
                $total_cost += $items_wholesale_cost;
                $total_amount += $grand_total;
            ?>
            <tr>
                <td><?= date('Y-m-d', strtotime($return['date'] ?? '')) ?></td>
                <td style="text-align: right;">
                    <?= implode('<br>', $items_details) ?>
                </td>
                <td><?= formatNumber($items_count) ?></td>
                <td><?= formatNumber($items_wholesale_cost) . ' د.ع' ?></td>
                <td><?= formatNumber($grand_total) . ' د.ع' ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr class="total">
                <td colspan="2">المجموع الكلي</td>
                <td><?= formatNumber($total_items) ?></td>
                <td><?= formatNumber($total_cost) . ' د.ع' ?></td>
                <td><?= formatNumber($total_amount) . ' د.ع' ?></td>
            </tr>
        </tfoot>
    </table>
</body>
</html>
<?php exit;