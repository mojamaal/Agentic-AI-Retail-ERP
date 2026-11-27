<?php
/**
 * Demo data for the fictional Sri Lankan retailer "ABC Retail": three stores (Colombo,
 * Kandy, Galle), a central warehouse and an online store, with 12 months of history and
 * built-in situations for the AI agents to find. All names and figures are invented.
 *
 *   php database/install.php --fresh      (recommended: rebuild `calipos-ai` and seed it)
 */
if (PHP_SAPI !== 'cli') { die('CLI only.'); }
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/commerce.php';
require_once __DIR__ . '/../includes/procurement.php';
require_once __DIR__ . '/../includes/accounting.php';
require_once __DIR__ . '/../includes/transfers.php';

if (strtolower(DB_NAME) === 'calipos') { fwrite(STDERR, "Refusing to seed the original CaliPOS database.\n"); exit(1); }
$pdo = db();
if ((int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn()) { echo "Products already exist — nothing seeded. Use: php database/install.php --fresh\n"; exit(0); }
mt_srand(2026);
$t0 = microtime(true);
$day = fn(int $offset) => date('Y-m-d', strtotime(($offset >= 0 ? "+$offset" : $offset) . ' days'));
function ins(string $table, array $row): int
{
    db()->prepare("INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    return (int) db()->lastInsertId();
}
function pick(array $a) { return $a[mt_rand(0, count($a) - 1)]; }

echo "Seeding ABC Retail into " . DB_NAME . "...\n";
$pdo->beginTransaction();

// ---------------- Settings, locations, users ----------------
foreach (['store_name' => 'ABC Retail', 'store_address' => 'No. 250, Galle Road, Colombo 03', 'store_phone' => '+94 11 255 0100', 'store_email' => 'hello@abcretail.example', 'tax_registration_no' => 'VAT-100234567-7000',
    'receipt_footer' => 'Thank you for shopping at ABC Retail!', 'return_window_days' => '14', 'return_policy' => 'Unused items may be returned within 14 days with the receipt. Faulty electrical items are inspected and then exchanged, repaired or refunded. Manufacturer warranty applies after 14 days. Personal care items cannot be returned once opened.'] as $k => $v)
    $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
$pdo->exec('DELETE FROM categories'); $pdo->exec('DELETE FROM attribute_values'); $pdo->exec('DELETE FROM attributes');

$pdo->prepare("UPDATE branches SET code='CMB', name='Colombo Store', type='store', min_staff=3, address=?, phone=? WHERE id=1")->execute(['No. 250, Galle Road, Colombo 03', '+94 11 255 0100']);
$B = ['cmb' => 1];
foreach (['kdy' => ['KDY', 'Kandy Store', 'store', 3, 'No. 18, Dalada Veediya, Kandy', '+94 81 220 0200'], 'gal' => ['GAL', 'Galle Store', 'store', 2, 'No. 42, Main Street, Galle', '+94 91 222 0300'],
    'whs' => ['WHS', 'Central Warehouse', 'warehouse', 4, 'Lot 7, Industrial Zone, Peliyagoda', '+94 11 293 0400'], 'web' => ['WEB', 'Online Store', 'online', 0, 'abcretail.example', '+94 11 255 0199']] as $k => $b)
    $B[$k] = ins('branches', ['code' => $b[0], 'name' => $b[1], 'type' => $b[2], 'min_staff' => $b[3], 'address' => $b[4], 'phone' => $b[5]]);

$pdo->exec("UPDATE users SET full_name = 'Admin', branch_id = 1, all_branches = 1 WHERE username = 'admin'");
$hash = password_hash('Demo@1234', PASSWORD_DEFAULT);
$U = ['admin' => (int) $pdo->query("SELECT id FROM users WHERE username='admin'")->fetchColumn()];
foreach ([['manager.cmb', 'Nadeesha Perera', 'manager', 'cmb', 0], ['manager.kdy', 'Ruwan Bandara', 'manager', 'kdy', 0], ['manager.gal', 'Shalini Fernando', 'manager', 'gal', 0],
    ['cashier.cmb', 'Kasun Silva', 'cashier', 'cmb', 0], ['cashier.kdy', 'Ishara Jayasuriya', 'cashier', 'kdy', 0], ['cashier.gal', 'Tharindu Gunawardena', 'cashier', 'gal', 0], ['sales.cmb', 'Hansini Rathnayake', 'sales_assistant', 'cmb', 0],
    ['procurement', 'Dilshan Wickramasinghe', 'procurement', 'whs', 1], ['warehouse', 'Chamara Dissanayake', 'warehouse', 'whs', 0], ['inventory', 'Piumi Senanayake', 'inventory', 'whs', 0],
    ['finance', 'Amila Herath', 'finance', 'cmb', 1], ['marketing', 'Sachini de Mel', 'marketing', 'cmb', 1], ['service', 'Fathima Rizna', 'customer_service', 'cmb', 1]] as [$u, $n, $r, $b, $all])
    $U[$u] = ins('users', ['username' => $u, 'password_hash' => $hash, 'full_name' => $n, 'email' => "$u@abcretail.example", 'role' => $r, 'branch_id' => $B[$b], 'all_branches' => $all]);

// ---------------- Categories & attributes ----------------
$C = [];
foreach (['Electronics' => ['Televisions', 'Mobile Phones', 'Laptops', 'Audio Equipment'], 'Household Appliances' => ['Washing Machines', 'Refrigerators', 'Fans & Cooling', 'Cleaning Equipment'],
    'Home & Kitchen' => ['Kitchen Appliances', 'Kitchen Accessories', 'Storage Products'], 'Furniture' => ['Living Room', 'Bedroom & Office'], 'Personal Care' => ['Skincare', 'Haircare', 'Grooming'], 'Other Consumer Goods' => ['Stationery & Travel']] as $parent => $subs) {
    $C[$parent] = ins('categories', ['name' => $parent]);
    foreach ($subs as $s) $C[$s] = ins('categories', ['name' => $s, 'parent_id' => $C[$parent]]);
}
$AV = [];
foreach (['Screen size' => ['32"', '43"', '55"'], 'Pack size' => ['200 ml', '400 ml'], 'Colour' => ['Black', 'White', 'Walnut', 'Silver']] as $an => $vals) {
    $aid = ins('attributes', ['name' => $an]);
    foreach ($vals as $v) $AV[$v] = ins('attribute_values', ['attribute_id' => $aid, 'value' => $v]);
}

// ---------------- Suppliers ----------------
$S = [];
foreach ([
    'apex'    => ['Apex Appliance Distributors', 'Nimal Perera', 12, 30, 'distributor'], 'lanka' => ['Lanka Home Imports', 'Sanduni Fernando', 25, 45, 'importer'],
    'quick'   => ['QuickSupply Wholesale', 'Ruwan Jayasuriya', 7, 14, 'wholesaler'], 'vision' => ['Vision Electronics (Pvt) Ltd', 'Chathuri Bandara', 10, 30, 'distributor'],
    'ceylon'  => ['Ceylon Furniture Works', 'Dinesh Kumara', 14, 21, 'manufacturer'], 'glow' => ['Glow Care Lanka', 'Mariam Nazeer', 6, 30, 'distributor'],
    'island'  => ['Island Digital Traders', 'Roshan de Silva', 8, 21, 'importer'], 'metro' => ['Metro Household Supplies', 'Kavindi Perera', 9, 30, 'wholesaler']] as $k => [$n, $contact, $lead, $terms, $type]) {
    $slug = strtolower(preg_replace('/[^a-z]/i', '', explode(' ', $n)[0]));
    $S[$k] = ins('suppliers', ['name' => $n, 'contact_person' => $contact, 'phone' => '011 2' . mt_rand(100000, 999999), 'email' => "orders@$slug.example", 'address' => pick(['Colombo 10', 'Nugegoda', 'Wattala', 'Kelaniya', 'Moratuwa']),
        'business_reg_no' => 'PV ' . mt_rand(10000, 99999), 'tax_id' => 'VAT-' . mt_rand(100000000, 999999999), 'payment_terms_days' => $terms, 'lead_time_days' => $lead, 'supplier_type' => $type, 'credit_limit' => 15000000]);
    ins('supplier_contacts', ['supplier_id' => $S[$k], 'name' => $contact, 'role' => 'Account manager', 'phone' => '077 ' . mt_rand(1000000, 9999999), 'email' => "orders@$slug.example"]);
    ins('supplier_contacts', ['supplier_id' => $S[$k], 'name' => pick(['Priyantha Alwis', 'Shehani Costa', 'Mohamed Irfan']), 'role' => 'Accounts', 'phone' => '076 ' . mt_rand(1000000, 9999999), 'email' => "accounts@$slug.example"]);
}

// ---------------- Products ----------------
// [name, category, brand, price, cost, demand/day (business), warranty months, suppliers (first = preferred), variants]
$catalog = [
    ['Electric Kettle 1.7L KT-204', 'Kitchen Appliances', 'Breville Lanka', 7500, 5000, 12.0, 12, ['apex', 'quick'], []],
    ['Power Blender 600W', 'Kitchen Appliances', 'NutriMax', 7200, 4800, 4.5, 12, ['apex', 'lanka', 'quick'], []],
    ['Rice Cooker 1.8L', 'Kitchen Appliances', 'Sakura', 9800, 6900, 5.0, 12, ['apex', 'metro'], []],
    ['Microwave Oven 20L', 'Kitchen Appliances', 'CoolTech', 32500, 25200, 0.9, 24, ['apex'], []],
    ['Coffee Machine Deluxe', 'Kitchen Appliances', 'BrewCo', 28500, 20500, 0.8, 12, ['lanka', 'apex'], []],
    ['Air Fryer 4L', 'Kitchen Appliances', 'NutriMax', 24900, 17800, 1.4, 12, ['lanka'], []],
    ['Sandwich Toaster', 'Kitchen Appliances', 'Sakura', 5400, 3600, 1.8, 6, ['metro', 'quick'], []],
    ['Coffee Accessory Kit', 'Kitchen Accessories', 'BrewCo', 3900, 2100, 0.3, 0, ['lanka'], []],
    ['Kitchen Storage Container Set', 'Kitchen Accessories', 'HomeBasics', 2450, 1350, 4.2, 0, ['metro'], []],
    ['Non-stick Pan Set (3 pc)', 'Kitchen Accessories', 'HomeBasics', 6900, 4300, 1.6, 6, ['metro', 'quick'], []],
    ['Knife Set with Block', 'Kitchen Accessories', 'SteelPro', 5200, 3100, 0.9, 0, ['metro'], []],
    ['Ceramic Dinner Set (24 pc)', 'Kitchen Accessories', 'Noritake Style', 14500, 9400, 0.35, 0, ['metro'], []],
    ['Storage Box Set (12 pc)', 'Storage Products', 'HomeBasics', 4800, 2600, 0.45, 0, ['metro'], []],
    ['Plastic Drawer Cabinet', 'Storage Products', 'HomeBasics', 8900, 6100, 0.7, 0, ['metro'], []],
    ['Smart TV', 'Televisions', 'Visio', 89500, 68000, 1.5, 24, ['vision', 'island'], ['32"', '43"', '55"']],
    ['Android Smartphone A15', 'Mobile Phones', 'Nova', 62500, 51500, 1.9, 12, ['island', 'vision'], []],
    ['Smartphone Pro Max', 'Mobile Phones', 'Nova', 189000, 162000, 0.35, 12, ['island'], []],
    ['Feature Phone Classic', 'Mobile Phones', 'Nova', 8900, 6800, 1.0, 12, ['island'], []],
    ['Laptop 14" i5', 'Laptops', 'Lexa', 215000, 184000, 0.4, 24, ['island'], []],
    ['Student Laptop 15"', 'Laptops', 'Lexa', 138000, 118000, 0.5, 12, ['island', 'vision'], []],
    ['Soundbar 2.1', 'Audio Equipment', 'Boom', 34900, 24500, 0.6, 12, ['vision'], []],
    ['Bluetooth Speaker Mini', 'Audio Equipment', 'Boom', 6500, 3900, 2.4, 6, ['vision', 'island'], []],
    ['Wireless Earbuds', 'Audio Equipment', 'Boom', 9900, 6100, 2.8, 6, ['island'], []],
    ['DVD Player Compact', 'Audio Equipment', 'Visio', 9500, 7200, 0.25, 12, ['vision'], []],
    ['Washing Machine 7kg', 'Washing Machines', 'CoolTech', 98500, 76000, 0.45, 60, ['apex', 'lanka'], []],
    ['Front Load Washer 8kg', 'Washing Machines', 'CoolTech', 156000, 124000, 0.18, 60, ['apex'], []],
    ['Refrigerator 250L', 'Refrigerators', 'FrostLine', 132000, 104000, 0.4, 60, ['apex', 'lanka'], []],
    ['Mini Bar Refrigerator', 'Refrigerators', 'FrostLine', 54000, 41000, 0.3, 36, ['lanka'], []],
    ['Stand Fan 16"', 'Fans & Cooling', 'Breeze', 11900, 8300, 2.6, 12, ['metro', 'quick'], []],
    ['Ceiling Fan', 'Fans & Cooling', 'Breeze', 14500, 10200, 1.1, 24, ['metro'], []],
    ['Vacuum Cleaner 1600W', 'Cleaning Equipment', 'CleanPro', 28900, 21000, 0.5, 12, ['lanka'], []],
    ['Spin Mop Bucket Set', 'Cleaning Equipment', 'CleanPro', 4200, 2500, 2.2, 0, ['metro', 'quick'], []],
    ['Electric Iron', 'Cleaning Equipment', 'Sakura', 5600, 3800, 2.0, 12, ['metro'], []],
    ['3-Seater Fabric Sofa', 'Living Room', 'Ceylon Wood', 128000, 86000, 0.14, 12, ['ceylon'], []],
    ['Coffee Table', 'Living Room', 'Ceylon Wood', 24500, 15500, 0.3, 6, ['ceylon'], ['Walnut', 'Black']],
    ['TV Stand Unit', 'Living Room', 'Ceylon Wood', 31500, 20500, 0.25, 6, ['ceylon'], []],
    ['Queen Bed Frame', 'Bedroom & Office', 'Ceylon Wood', 92000, 63000, 0.12, 12, ['ceylon'], []],
    ['Office Chair Ergo', 'Bedroom & Office', 'SitWell', 26500, 17000, 0.7, 12, ['ceylon', 'metro'], ['Black', 'White']],
    ['Study Desk', 'Bedroom & Office', 'Ceylon Wood', 19800, 12800, 0.4, 6, ['ceylon'], []],
    ['Aloe Face Wash 150ml', 'Skincare', 'GlowCare', 1150, 640, 4.8, 0, ['glow'], []],
    ['Sunscreen SPF50', 'Skincare', 'GlowCare', 2400, 1450, 2.6, 0, ['glow'], []],
    ['Moisturising Lotion', 'Skincare', 'GlowCare', 1850, 1080, 2.4, 0, ['glow'], []],
    ['Herbal Shampoo', 'Haircare', 'GlowCare', 1350, 780, 3.6, 0, ['glow', 'quick'], ['200 ml', '400 ml']],
    ['Hair Dryer 1800W', 'Haircare', 'StylePro', 6800, 4400, 0.9, 12, ['glow', 'metro'], []],
    ['Beard Trimmer', 'Grooming', 'StylePro', 7900, 5100, 1.3, 12, ['island', 'glow'], []],
    ['Electric Shaver', 'Grooming', 'StylePro', 11500, 8200, 0.5, 12, ['island'], []],
    ['Travel Suitcase 24"', 'Stationery & Travel', 'RoadStar', 16900, 11200, 0.5, 12, ['metro'], []],
    ['School Backpack', 'Stationery & Travel', 'RoadStar', 5900, 3400, 1.2, 3, ['metro'], []],
    ['Rechargeable Torch', 'Stationery & Travel', 'BrightLite', 3200, 1950, 1.1, 6, ['quick'], []],
];
$V = [];   // variant id => info
$N = [];   // product name (+ variant) => variant id
$n = 100;
foreach ($catalog as [$name, $cat, $brand, $price, $cost, $demand, $war, $sups, $variants]) {
    $desc = "$brand $name. " . ($war ? "Includes a $war-month warranty." : 'Everyday quality for Sri Lankan homes.');
    $incomplete = in_array($name, ['Rechargeable Torch', 'School Backpack', 'Knife Set with Block'], true);
    $pid = ins('products', ['name' => $name, 'category_id' => $C[$cat], 'brand' => $brand, 'manufacturer' => "$brand Manufacturing", 'description' => $incomplete ? null : $desc, 'tax_rate' => 0, 'warranty_months' => $war,
        'warranty_terms' => $war ? 'Covers manufacturing defects; excludes physical or water damage.' : null, 'weight_kg' => round($cost / 9000 + 0.2, 2), 'dimensions' => mt_rand(10, 60) . ' x ' . mt_rand(10, 40) . ' x ' . mt_rand(5, 30) . ' cm',
        'track_serial' => in_array($cat, ['Televisions', 'Mobile Phones', 'Laptops', 'Washing Machines', 'Refrigerators'], true) ? 1 : 0, 'created_by' => $U['admin']]);
    foreach ($variants ?: [null] as $i => $label) {
        $mult = $label === '43"' ? 1.35 : ($label === '55"' ? 1.9 : ($label === '400 ml' ? 1.65 : ($label === '32"' ? 0.78 : 1)));
        $p = round($price * $mult / 50) * 50; $c = round($cost * $mult / 10) * 10; $d = $demand / max(1, count($variants));
        $sku = $name === 'Electric Kettle 1.7L KT-204' ? 'KT-204' : strtoupper(substr(preg_replace('/[^a-z]/i', '', $name), 0, 4)) . '-' . (++$n);
        $reorder = max(2, (int) ceil($d * 6));
        $vid = ins('product_variants', ['product_id' => $pid, 'sku' => $sku, 'barcode' => generate_barcode(), 'variant_label' => $label, 'price' => $p, 'cost_price' => $c, 'reorder_level' => $reorder, 'safety_stock' => (int) ceil($d * 3)]);
        if ($label) ins('variant_attribute_values', ['variant_id' => $vid, 'attribute_value_id' => $AV[$label]]);
        $V[$vid] = ['name' => $name, 'label' => $label, 'price' => $p, 'cost' => $c, 'demand' => $d, 'reorder' => $reorder, 'cat' => $cat, 'sups' => $sups, 'war' => $war];
        $N[$name . ($label ? " $label" : '')] = $vid;
    }
}
// Supplier price lists and history
foreach ($V as $vid => $v) {
    foreach ($v['sups'] as $i => $sk) {
        $price = $v['cost'] * [1.0, 0.969, 1.031][$i % 3];
        $lead = null;
        if ($v['name'] === 'Power Blender 600W') { [$price, $lead] = ['apex' => [4800, 12], 'lanka' => [4650, 25], 'quick' => [4950, 7]][$sk]; }
        if ($v['name'] === 'Electric Kettle 1.7L KT-204') { [$price, $lead] = ['apex' => [5000, 10], 'quick' => [5250, 6]][$sk]; }
        $price = round($price / 10) * 10;
        // Lanka Home Imports and Vision raised prices ~two months ago.
        $before = $sk === 'lanka' ? round($price / 1.12 / 10) * 10 : ($sk === 'vision' ? round($price / 1.065 / 10) * 10 : ($sk === 'glow' ? round($price / 1.02 / 10) * 10 : $price));
        ins('supplier_products', ['supplier_id' => $S[$sk], 'variant_id' => $vid, 'unit_price' => $price, 'lead_time_days' => $lead, 'is_preferred' => $i === 0 ? 1 : 0, 'min_order_qty' => $v['cost'] > 40000 ? 2 : 10, 'supplier_sku' => strtoupper(substr($sk, 0, 2)) . '-' . (1000 + $vid)]);
        ins('supplier_price_history', ['supplier_id' => $S[$sk], 'variant_id' => $vid, 'price' => $before, 'effective_date' => $day(-320)]);
        if ($before != $price) ins('supplier_price_history', ['supplier_id' => $S[$sk], 'variant_id' => $vid, 'price' => $price, 'effective_date' => $day(-mt_rand(40, 70))]);
    }
}

// ---------------- Customers ----------------
$first = ['Kasun', 'Nimali', 'Dilshan', 'Chamari', 'Ruwan', 'Sanduni', 'Tharindu', 'Ishara', 'Amila', 'Nadeesha', 'Chathura', 'Piumi', 'Lahiru', 'Hansini', 'Roshan', 'Kavindi', 'Sachini', 'Dinesh', 'Thilini', 'Chanaka', 'Fathima', 'Mohamed', 'Priya', 'Suresh', 'Anjali'];
$last = ['Perera', 'Fernando', 'Silva', 'Jayasuriya', 'Bandara', 'Wickramasinghe', 'Rathnayake', 'Gunawardena', 'Senanayake', 'Dissanayake', 'Nazeer', 'Rajapaksa', 'Kumar', 'de Alwis'];
$cust = [];
for ($i = 0; $i < 260; $i++) {
    $name = pick($first) . ' ' . pick($last); $loyal = mt_rand(1, 100) <= 55;
    $cust[] = ins('customers', ['name' => $name, 'phone' => '07' . pick([0, 1, 2, 5, 6, 7, 8]) . sprintf('%07d', 1000000 + $i * 3517), 'email' => mt_rand(0, 1) ? strtolower(str_replace(' ', '.', $name)) . $i . '@mail.example' : null, 'address' => pick(['Colombo 05', 'Dehiwala', 'Kandy', 'Peradeniya', 'Galle', 'Matara', 'Negombo']),
        'loyalty_member' => $loyal ? 1 : 0, 'marketing_consent' => mt_rand(1, 100) <= 70 ? 1 : 0, 'preferred_channel' => pick(['sms', 'email', 'sms']), 'preferences' => mt_rand(0, 3) ? null : pick(['Prefers kitchen appliances', 'Interested in smart home', 'Buys on promotions']),
        'customer_group' => $i % 37 === 0 ? 'wholesale' : 'retail', 'created_at' => $day(-mt_rand(100, 400)) . ' 10:00:00']);
}
$inactive = array_slice($cust, 0, 24);          // frequent buyers who stopped 90+ days ago
$regular = array_slice($cust, 24);

// ---------------- Promotions (before sales so history can reference one) ----------------
$promo = function (array $row, array $variants = [], array $cats = []) use ($U) {
    $id = ins('promotions', $row + ['created_by' => $U['marketing']]);
    foreach ($variants as $v) ins('promotion_items', ['promotion_id' => $id, 'variant_id' => $v]);
    foreach ($cats as $c) ins('promotion_items', ['promotion_id' => $id, 'category_id' => $c]);
    return $id;
};
$oldPromo = $promo(['name' => 'Avurudu Kitchen Savings', 'type' => 'percent', 'value' => 10, 'start_date' => $day(-230), 'end_date' => $day(-200), 'status' => 'ended', 'approved_by' => $U['admin']], [], [$C['Kitchen Appliances']]);
$promo(['name' => 'Year-End Furniture 15% Off', 'type' => 'percent', 'value' => 15, 'start_date' => $day(-5), 'end_date' => $day(35), 'status' => 'active', 'approved_by' => $U['admin']], [], [$C['Furniture']]);
$promo(['name' => 'Buy 2 Get 1 Free: Storage Sets', 'type' => 'bogo', 'buy_qty' => 2, 'get_qty' => 1, 'start_date' => $day(-10), 'end_date' => $day(20), 'status' => 'active', 'approved_by' => $U['admin']], [$N['Kitchen Storage Container Set']]);
$promo(['name' => 'Loyalty Members: 8% on Skincare', 'type' => 'percent', 'value' => 8, 'loyalty_only' => 1, 'start_date' => $day(-20), 'end_date' => $day(40), 'status' => 'active', 'approved_by' => $U['admin']], [], [$C['Skincare']]);
$promo(['name' => 'Online Rs. 500 Off Fans', 'type' => 'fixed', 'value' => 500, 'coupon_code' => 'COOL500', 'channel' => 'online', 'start_date' => $day(-3), 'end_date' => $day(25), 'status' => 'active', 'approved_by' => $U['admin']], [], [$C['Fans & Cooling']]);
$promo(['name' => 'New Year Kitchen Deals', 'type' => 'percent', 'value' => 10, 'start_date' => $day(30), 'end_date' => $day(60), 'status' => 'pending'], [], [$C['Kitchen Appliances']]);
ins('price_rules', ['variant_id' => $N['Electric Kettle 1.7L KT-204'], 'customer_group' => 'wholesale', 'price' => 6600, 'created_by' => $U['marketing']]);
ins('price_rules', ['variant_id' => $N['Bluetooth Speaker Mini'], 'channel' => 'online', 'price' => 6200, 'created_by' => $U['marketing']]);

// ---------------- 12 months of sales ----------------
$insSale = $pdo->prepare("INSERT INTO sales (invoice_number, branch_id, customer_id, cashier_id, subtotal, discount_amount, tax_amount, total_amount, status, channel, delivery_fee, promo_discount, sale_date, created_at) VALUES (?,?,?,?,?,?,0,?,'completed',?,?,?,?,?)");
$insItem = $pdo->prepare('INSERT INTO sale_items (sale_id, variant_id, quantity, unit_price, unit_cost, discount_amount, line_total, promotion_id) VALUES (?,?,?,?,?,?,?,?)');
$insPay = $pdo->prepare('INSERT INTO sale_payments (sale_id, method, amount, tendered_amount, change_amount) VALUES (?,?,?,?,?)');
$seq = []; $codes = [1 => '', $B['kdy'] => 'KDY-', $B['gal'] => 'GAL-', $B['whs'] => 'WHS-'];
$locations = [ // branch => [share of demand, cashier, channel]
    1 => [0.42, $U['cashier.cmb'], 'store'], $B['kdy'] => [0.24, $U['cashier.kdy'], 'store'], $B['gal'] => [0.18, $U['cashier.gal'], 'store'], $B['whs'] => [0.16, $U['warehouse'], 'online']];
$noSaleSince = ['DVD Player Compact' => 125, 'Coffee Accessory Kit' => 70];
$kandyOut = [$N['Rice Cooker 1.8L'] => 19, $N['Smart TV 43"'] => 17];   // stocked out in Kandy for N days
$monthly = [];  // supplier => month => variant => qty
$sold30 = []; $salesCount = 0; $soldTv = [];
for ($d = -365; $d <= 0; $d++) {
    $date = $day($d); $dow = (int) date('N', strtotime($date)); $month = substr($date, 0, 7);
    $season = (in_array((int) date('n', strtotime($date)), [4, 12], true) ? 1.3 : 1.0) * (0.86 + 0.14 * (365 + $d) / 365) * ($dow >= 6 ? 1.28 : 0.9);
    foreach ($locations as $br => [$share, $cashier, $channel]) {
        // Draw this location's demand for the day, then pack it into receipts.
        $units = [];
        foreach ($V as $vid => $v) {
            if (isset($noSaleSince[$v['name']]) && $d > -$noSaleSince[$v['name']]) continue;
            if ($br === $B['kdy'] && isset($kandyOut[$vid]) && $d > -$kandyOut[$vid]) continue;
            $mean = $v['demand'] * $share * $season;
            if ($br === $B['kdy'] && $d > -30) $mean *= 0.9;
            if ($br === $B['gal'] && $v['cat'] === 'Kitchen Appliances' && $d > -30) $mean *= 1.3;
            $q = (int) floor($mean) + (mt_rand(1, 1000) <= (int) (($mean - floor($mean)) * 1000) ? 1 : 0);
            for ($u = 0; $u < $q; $u++) $units[] = $vid;
        }
        if ($d === 0) $units = array_slice($units, 0, (int) (count($units) * min(1, max(0.15, ((int) date('G') - 8) / 12))));
        shuffle($units);
        while ($units) {
            $lines = [];
            foreach (array_splice($units, 0, mt_rand(1, 100) <= 62 ? 1 : mt_rand(2, 3)) as $vid) $lines[$vid] = ($lines[$vid] ?? 0) + 1;
            $c = null;
            if ($channel === 'online' || mt_rand(1, 100) <= 55) {
                $c = ($d < -95 && mt_rand(1, 100) <= 9) ? pick($inactive) : pick($regular);
            }
            $sub = 0; $disc = 0; $promoDisc = 0; $rows = [];
            foreach ($lines as $vid => $q) {
                $v = $V[$vid]; $gross = $v['price'] * $q; $ld = 0; $pid = null;
                if ($v['cat'] === 'Kitchen Appliances' && $d >= -230 && $d <= -200) { $ld = round($gross * 0.1); $pid = $oldPromo; $promoDisc += $ld; }
                elseif (mt_rand(1, 100) <= 6) $ld = round($gross * 0.05);
                $rows[] = [$vid, $q, $v['price'], $v['cost'], $ld, $gross - $ld, $pid]; $sub += $gross; $disc += $ld;
                $monthly[$v['sups'][0]][$month][$vid] = ($monthly[$v['sups'][0]][$month][$vid] ?? 0) + $q;
            }
            $fee = $channel === 'online' ? 750 : 0;
            $total = $sub - $disc + $fee;
            $ch = $channel === 'online' ? pick(['online', 'online', 'online', 'whatsapp', 'social', 'marketplace']) : 'store';
            $time = $d === 0 ? sprintf('%02d:%02d:00', mt_rand(8, max(8, (int) date('G') - 1)), mt_rand(0, 59)) : sprintf('%02d:%02d:00', mt_rand(9, 20), mt_rand(0, 59));
            if ($d === 0 && "$date $time" > date('Y-m-d H:i:s')) $time = date('H:i:00', time() - 600);
            $seq[$br] = ($seq[$br] ?? 0) + 1;
            $inv = $codes[$br] . 'INV-' . sprintf('%06d', $seq[$br]);
            $insSale->execute([$inv, $br, $c, $cashier, $sub, $disc, $total, $ch, $fee, $promoDisc, "$date $time", "$date $time"]);
            $sid = (int) $pdo->lastInsertId(); $salesCount++;
            foreach ($rows as $r) { $insItem->execute([$sid, ...$r]); if ($d > -40 && in_array($V[$r[0]]['name'], ['Smart TV', 'Washing Machine 7kg', 'Laptop 14" i5'], true)) $soldTv[] = [$r[0], $br, $sid, $date, $V[$r[0]]['war']]; }
            $m = $channel === 'online' ? pick(['card', 'card', 'cash', 'bank_transfer']) : pick(['cash', 'cash', 'cash', 'card', 'card', 'mobile_wallet']);
            $insPay->execute([$sid, $m, $total, $m === 'cash' ? ceil($total / 100) * 100 : null, $m === 'cash' ? ceil($total / 100) * 100 - $total : null]);
        }
    }
}
echo "  sales: $salesCount\n";
// Television buyers mostly have no audio equipment yet (cross-sell opportunity comes naturally).

// ---------------- Current stock ----------------
$stock = [];
foreach ($V as $vid => $v) foreach ([1 => [0.42, 24], $B['kdy'] => [0.24, 22], $B['gal'] => [0.18, 22], $B['whs'] => [0.16, 55]] as $br => [$share, $coverDays]) {
    $d = $v['demand'] * ($br === $B['whs'] ? 1 : $share);
    $stock[$vid][$br] = max($br === $B['whs'] ? 6 : 2, (int) round($d * $coverDays * (mt_rand(85, 125) / 100)) + ($br === $B['whs'] ? 4 : 1));
}
$set = function (string $name, array $q) use (&$stock, $N, $B) { foreach ($q as $k => $n) $stock[$N[$name]][$k === 'cmb' ? 1 : $B[$k]] = $n; };
$set('Electric Kettle 1.7L KT-204', ['cmb' => 18, 'kdy' => 6, 'gal' => 4, 'whs' => 10]);
$set('Rice Cooker 1.8L', ['kdy' => 0, 'cmb' => 74]);
$set('Smart TV 43"', ['kdy' => 0, 'cmb' => 19]);
$set('Ceramic Dinner Set (24 pc)', ['cmb' => 65, 'kdy' => 1]);
$set('Storage Box Set (12 pc)', ['cmb' => 150, 'kdy' => 60, 'gal' => 55, 'whs' => 135]);
$set('Washing Machine 7kg', ['kdy' => 0, 'cmb' => 3, 'gal' => 1, 'whs' => 7]);
$set('DVD Player Compact', ['cmb' => 22, 'whs' => 48]);
$set('Power Blender 600W', ['cmb' => 17, 'kdy' => 9, 'gal' => 7, 'whs' => 12]);
$insBs = $pdo->prepare('INSERT INTO branch_stock (variant_id, branch_id, stock_qty, damaged_qty, price, cost_price, reorder_level) VALUES (?,?,?,?,?,?,?)');
$insMove = $pdo->prepare('INSERT INTO stock_movements (variant_id, branch_id, change_qty, type, balance_after, note, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)');
$pdo->exec('DELETE FROM branch_stock');
foreach ($stock as $vid => $per) {
    $total = 0; $damagedTotal = 0;
    foreach ($per as $br => $q) {
        $reorder = $br === $B['whs'] ? $V[$vid]['reorder'] * 2 : max(1, (int) ceil($V[$vid]['reorder'] * [1 => 0.42, $B['kdy'] => 0.3, $B['gal'] => 0.25][$br]));
        $damaged = $br === 1 && $vid % 11 === 0 ? 2 : 0;
        $insBs->execute([$vid, $br, $q, $damaged, $V[$vid]['price'], $V[$vid]['cost'], $reorder]);
        $age = in_array($V[$vid]['name'], ['DVD Player Compact', 'Storage Box Set (12 pc)'], true) ? mt_rand(130, 220) : mt_rand(3, 55);
        if ($q > 0) $insMove->execute([$vid, $br, $q, 'purchase', $q, 'Stock received', $U['warehouse'], $day(-$age) . ' 09:30:00']);
        $total += $q; $damagedTotal += $damaged;
    }
    $pdo->prepare('UPDATE product_variants SET stock_qty = ?, damaged_qty = ? WHERE id = ?')->execute([$total, $damagedTotal, $vid]);
}
// Bins in the warehouse (a few items still waiting for put-away)
$bins = [];
foreach (['A' => 'Small appliances', 'B' => 'Electronics (secure)', 'C' => 'Large appliances', 'D' => 'Furniture', 'E' => 'Personal care & goods'] as $z => $label) for ($i = 1; $i <= 4; $i++) $bins[$z][] = ins('bins', ['branch_id' => $B['whs'], 'code' => "$z-0$i", 'zone' => $label]);
$zone = ['Kitchen Appliances' => 'A', 'Kitchen Accessories' => 'A', 'Televisions' => 'B', 'Mobile Phones' => 'B', 'Laptops' => 'B', 'Audio Equipment' => 'B', 'Washing Machines' => 'C', 'Refrigerators' => 'C', 'Fans & Cooling' => 'C', 'Living Room' => 'D', 'Bedroom & Office' => 'D'];
foreach ($V as $vid => $v) if (!in_array($v['name'], ['Air Fryer 4L', 'Electric Shaver', 'Study Desk'], true)) ins('variant_bins', ['variant_id' => $vid, 'branch_id' => $B['whs'], 'bin_id' => pick($bins[$zone[$v['cat']] ?? 'E'])]);
// Serial numbers
foreach (array_slice($soldTv, -60) as $i => [$vid, $br, $sid, $date, $war]) ins('serial_numbers', ['variant_id' => $vid, 'serial' => 'SN' . (260000 + $i), 'branch_id' => $br, 'status' => 'sold', 'sale_id' => $sid, 'warranty_until' => date('Y-m-d', strtotime("$date +$war months"))]);
foreach (['Smart TV 55"', 'Washing Machine 7kg', 'Refrigerator 250L'] as $name) for ($i = 0; $i < 5; $i++) ins('serial_numbers', ['variant_id' => $N[$name], 'serial' => 'SN-' . $N[$name] . '-' . (900 + $i), 'branch_id' => $B['whs']]);

// ---------------- Purchasing history (monthly replenishment per supplier) ----------------
$poSeq = 0; $grnSeq = 0; $recent = [];
$makePO = function (int $supplier, array $lines, string $orderDate, string $expected, string $status, ?string $received = null, int $rejected = 0, ?int $branch = null) use (&$poSeq, &$grnSeq, $U, $B) {
    $branch = $branch ?? $B['whs'];
    $total = array_sum(array_map(fn($l) => $l[1] * $l[2], $lines));
    $po = ins('purchase_orders', ['po_number' => 'WHS-PO-' . sprintf('%06d', ++$poSeq), 'branch_id' => $branch, 'supplier_id' => $supplier, 'status' => $status, 'order_date' => $orderDate, 'expected_date' => $expected, 'subtotal' => $total, 'total_amount' => $total,
        'sent_at' => "$orderDate 11:00:00", 'confirmed_at' => $status === 'ordered' && $expected < date('Y-m-d') ? null : "$orderDate 16:00:00", 'created_by' => $U['procurement'], 'created_at' => "$orderDate 10:00:00"]);
    $items = [];
    foreach ($lines as [$v, $q, $c]) $items[] = [ins('purchase_order_items', ['po_id' => $po, 'variant_id' => $v, 'quantity' => $q, 'unit_cost' => $c, 'received_qty' => $received ? $q : 0]), $v, $q, $c];
    $grn = null;
    if ($received) {
        $grn = ins('goods_received_notes', ['grn_number' => 'WHS-GRN-' . sprintf('%06d', ++$grnSeq), 'po_id' => $po, 'branch_id' => $branch, 'received_date' => $received, 'total_amount' => $total, 'created_by' => $U['warehouse'], 'created_at' => "$received 14:00:00"]);
        foreach ($items as $i => [$pi, $v, $q, $c]) ins('grn_items', ['grn_id' => $grn, 'po_item_id' => $pi, 'variant_id' => $v, 'quantity' => $q, 'unit_cost' => $c, 'rejected_qty' => $i === 0 ? $rejected : 0]);
    }
    return [$po, $grn, $total, 'WHS-PO-' . sprintf('%06d', $poSeq)];
};
$late = ['lanka' => 55, 'apex' => 12, 'quick' => 4, 'vision' => 18, 'ceylon' => 35, 'glow' => 6, 'island' => 15, 'metro' => 22];  // % of late deliveries
foreach ($monthly as $sk => $months) {
    ksort($months);
    foreach ($months as $month => $qty) {
        $order = "$month-03";
        if ($order >= $day(-12)) continue;
        $lines = []; foreach ($qty as $vid => $q) $lines[] = [$vid, $q, $V[$vid]['cost']];
        $lead = ['apex' => 12, 'lanka' => 25, 'quick' => 7, 'vision' => 10, 'ceylon' => 14, 'glow' => 6, 'island' => 8, 'metro' => 9][$sk];
        $expected = date('Y-m-d', strtotime("$order +$lead days"));
        $got = date('Y-m-d', strtotime($expected . (mt_rand(1, 100) <= $late[$sk] ? ' +' . mt_rand(2, 9) . ' days' : ' -' . mt_rand(0, 1) . ' days')));
        if ($got > $day(-1)) $got = $day(-1);
        [$po, $grn, $total] = $makePO($S[$sk], $lines, $order, $expected, 'received', $got, mt_rand(1, 100) <= 12 ? mt_rand(1, 4) : 0);
        if ($got < $day(-40)) { ins('supplier_payments', ['supplier_id' => $S[$sk], 'branch_id' => $B['whs'], 'po_id' => $po, 'amount' => $total, 'payment_method' => 'bank_transfer', 'payment_date' => min($day(-1), date('Y-m-d', strtotime("$got +25 days"))), 'created_by' => $U['finance']]); }
        else $recent[] = [$sk, $po, $grn, $total, $got];
    }
}
// Open orders: incoming kettles, two overdue orders, one awaiting confirmation
$K = $N['Electric Kettle 1.7L KT-204'];
$makePO($S['apex'], [[$K, 100, 5000]], $day(-1), $day(10), 'ordered');
$makePO($S['lanka'], [[$N['Air Fryer 4L'], 40, $V[$N['Air Fryer 4L']]['cost']], [$N['Vacuum Cleaner 1600W'], 15, $V[$N['Vacuum Cleaner 1600W']]['cost']]], $day(-34), $day(-9), 'ordered');
$makePO($S['ceylon'], [[$N['Queen Bed Frame'], 6, $V[$N['Queen Bed Frame']]['cost']]], $day(-18), $day(-3), 'ordered');
$pdo->exec("UPDATE purchase_orders SET confirmed_at = NULL WHERE status = 'ordered' AND order_date > CURDATE() - INTERVAL 2 DAY");

// Supplier invoices for recent receipts; one overbilled by Rs. 50,000
$invNo = 5000;
foreach ($recent as $i => [$sk, $po, $grn, $total, $got]) {
    $terms = (int) $pdo->query('SELECT payment_terms_days FROM suppliers WHERE id = ' . $S[$sk])->fetchColumn();
    $due = date('Y-m-d', strtotime("$got +$terms days"));
    if ($i % 3 === 0) $due = $day(mt_rand(1, 6));
    ins('supplier_invoices', ['invoice_number' => strtoupper(substr($sk, 0, 3)) . '-' . (++$invNo), 'supplier_id' => $S[$sk], 'branch_id' => $B['whs'], 'po_id' => $po, 'grn_id' => $grn, 'invoice_date' => $got, 'due_date' => $due, 'amount' => $total, 'expected_amount' => $total, 'status' => 'unpaid', 'created_by' => $U['finance']]);
}
[$po, $grn] = $makePO($S['apex'], [[$N['Rice Cooker 1.8L'], 60, 6900], [$N['Sandwich Toaster'], 55, 3600], [$K, 17, 5000], [$N['Power Blender 600W'], 1, 3000]], $day(-16), $day(-5), 'received', $day(-5));
$pdo->exec("UPDATE purchase_order_items SET unit_cost = 700000 - (SELECT x FROM (SELECT SUM(quantity*unit_cost) x FROM purchase_order_items WHERE po_id = $po AND variant_id <> {$N['Power Blender 600W']}) t) WHERE po_id = $po AND variant_id = {$N['Power Blender 600W']}");
$pdo->exec("UPDATE grn_items SET unit_cost = (SELECT unit_cost FROM purchase_order_items WHERE id = grn_items.po_item_id) WHERE grn_id = $grn");
$pdo->exec("UPDATE purchase_orders SET subtotal = 700000, total_amount = 700000 WHERE id = $po"); $pdo->exec("UPDATE goods_received_notes SET total_amount = 700000 WHERE id = $grn");
ins('supplier_invoices', ['invoice_number' => 'APX-7741', 'supplier_id' => $S['apex'], 'branch_id' => $B['whs'], 'po_id' => $po, 'grn_id' => $grn, 'invoice_date' => $day(-4), 'due_date' => $day(5), 'amount' => 750000, 'expected_amount' => 700000, 'status' => 'disputed', 'note' => 'Invoice is higher than the goods received', 'created_by' => $U['finance']]);
$pdo->exec('DELETE FROM supplier_balances');
$pdo->exec("INSERT INTO supplier_balances (supplier_id, branch_id, balance) SELECT supplier_id, branch_id, SUM(amount - paid_amount) FROM supplier_invoices WHERE status <> 'paid' GROUP BY supplier_id, branch_id");
$pdo->exec('UPDATE suppliers s SET balance = COALESCE((SELECT SUM(balance) FROM supplier_balances b WHERE b.supplier_id = s.id), 0)');

// Pending requisition raised by the Kandy manager
$_SESSION['user'] = ['id' => $U['manager.kdy'], 'role' => 'manager', 'branch_id' => $B['kdy'], 'all_branches' => 0, 'full_name' => 'Ruwan Bandara'];
create_requisition($pdo, $B['whs'], $S['metro'], [['variant_id' => $N['Stand Fan 16"'], 'qty' => 60], ['variant_id' => $N['Electric Iron'], 'qty' => 40]], 'Warm season demand requested by Kandy', '', 'manual', $day(14));
unset($_SESSION['user']);

// ---------------- Expenses, cash, assets, budgets ----------------
$cat = $pdo->query('SELECT name, id FROM expense_categories')->fetchAll(PDO::FETCH_KEY_PAIR);
ins('cash_transactions', ['txn_date' => $day(-366), 'branch_id' => 1, 'type' => 'owner_investment', 'to_account' => 'bank', 'amount' => 120000000, 'note' => 'Opening capital', 'created_by' => $U['admin']]);
ins('cash_transactions', ['txn_date' => $day(-366), 'branch_id' => 1, 'type' => 'owner_investment', 'to_account' => 'cash', 'amount' => 1500000, 'note' => 'Opening cash', 'created_by' => $U['admin']]);
ins('goods_received_notes', ['grn_number' => 'WHS-GRN-OPEN', 'po_id' => (int) $pdo->query('SELECT MIN(id) FROM purchase_orders')->fetchColumn(), 'branch_id' => $B['whs'], 'received_date' => $day(-366), 'total_amount' => 0, 'notes' => 'Opening balance']);
$pdo->exec("DELETE FROM goods_received_notes WHERE grn_number = 'WHS-GRN-OPEN'");
for ($m = 11; $m >= 0; $m--) {
    $first1 = date('Y-m-01', strtotime("first day of -$m months"));
    foreach ([1 => 1.0, $B['kdy'] => 0.7, $B['gal'] => 0.55, $B['whs'] => 0.8] as $br => $f) {
        foreach ([['Rent', 'Monthly rent', 420000], ['Electricity', 'Electricity bill', 135000], ['Water', 'Water bill', 18000], ['Internet & Telephone', 'Internet and phones', 32000]] as [$c, $d, $a])
            ins('expenses', ['category_id' => $cat[$c], 'branch_id' => $br, 'description' => $d, 'amount' => round($a * $f * mt_rand(92, 112) / 100, -2), 'expense_date' => $first1, 'payment_method' => 'bank_transfer', 'created_by' => $U['finance']]);
        if ($m % 2 === 0) ins('expenses', ['category_id' => $cat[pick(['Marketing', 'Transportation', 'Maintenance'])], 'branch_id' => $br, 'description' => pick(['Social media promotion', 'Delivery van fuel', 'Store repairs', 'Printed banners']), 'amount' => round(mt_rand(20000, 90000) * $f, -2), 'expense_date' => max($day(-364), date('Y-m-d', strtotime("$first1 +" . mt_rand(2, 20) . ' days'))) <= $day(0) ? min($day(0), date('Y-m-d', strtotime("$first1 +" . mt_rand(2, 20) . ' days'))) : $first1, 'payment_method' => 'cash', 'created_by' => $U['finance']]);
    }
}
$pdo->exec('DELETE FROM expenses WHERE expense_date > CURDATE()');
for ($i = 0; $i < 2; $i++) ins('expenses', ['category_id' => $cat['Transportation'], 'branch_id' => 1, 'description' => 'Lorry hire — Colombo to Kandy', 'amount' => 38500, 'expense_date' => $day(-6), 'payment_method' => 'cash', 'created_by' => $U['finance']]);
foreach ([['Delivery lorry', 'Vehicle', 'whs', -330, 9800000, 1500000, 96], ['POS terminals and printers', 'IT equipment', 'cmb', -340, 1450000, 100000, 48], ['Warehouse racking', 'Equipment', 'whs', -350, 3200000, 200000, 120], ['Kandy showroom fit-out', 'Fixtures', 'kdy', -280, 2600000, 0, 84], ['Standby generator', 'Equipment', 'gal', -200, 1150000, 100000, 96]] as [$n1, $c, $br, $off, $cost, $salv, $life])
    ins('fixed_assets', ['name' => $n1, 'category' => $c, 'branch_id' => $br === 'cmb' ? 1 : $B[$br], 'purchase_date' => $day($off), 'cost' => $cost, 'salvage_value' => $salv, 'life_months' => $life]);
// Takings are banked every week, leaving a working float in the tills.
$weekly = $pdo->query("SELECT YEARWEEK(s.sale_date, 1) AS w, MAX(DATE(s.sale_date)) AS d, s.branch_id AS b, SUM(p.amount) AS cash FROM sales s JOIN sale_payments p ON p.sale_id = s.id WHERE p.method = 'cash' AND s.sale_date < CURDATE() - INTERVAL 3 DAY GROUP BY w, b ORDER BY w, b")->fetchAll();
foreach ($weekly as $row) ins('cash_transactions', ['txn_date' => $row['d'], 'branch_id' => $row['b'], 'type' => 'deposit', 'from_account' => 'cash', 'to_account' => 'bank', 'amount' => floor($row['cash'] * 0.985 / 1000) * 1000, 'note' => 'Weekly banking of takings', 'created_by' => $U['finance']]);
ins('budgets', ['period' => date('Y-m'), 'category' => 'purchasing', 'amount' => 90000000]);
$pdo->prepare("UPDATE settings SET setting_value = '90000000' WHERE setting_key = 'purchase_budget_monthly'")->execute();
foreach ([[-6, 'FUEL STATION PELIYAGODA', -18500], [-4, 'CARD SETTLEMENT', 412300], [-3, 'BANK CHARGES', -1250], [-2, 'ONLINE TRANSFER IN', 98500], [-1, 'CEB ELECTRICITY', -135000]] as [$o, $desc, $amt]) ins('bank_statement_lines', ['txn_date' => $day($o), 'description' => $desc, 'amount' => $amt]);

// ---------------- People ----------------
$positions = ['cmb' => [['Store operations', 'Cashier', 4], ['Sales and marketing', 'Sales Assistant', 3], ['Management', 'Store Manager', 1], ['Finance and accounting', 'Accountant', 1], ['Customer service', 'CS Executive', 1]],
    'kdy' => [['Store operations', 'Cashier', 2], ['Sales and marketing', 'Sales Assistant', 2], ['Management', 'Store Manager', 1]], 'gal' => [['Store operations', 'Cashier', 2], ['Sales and marketing', 'Sales Assistant', 1], ['Management', 'Store Manager', 1]],
    'whs' => [['Inventory and warehouse', 'Storekeeper', 5], ['Procurement and purchasing', 'Procurement Officer', 2], ['Inventory and warehouse', 'Driver', 2]]];
$emps = []; $e = 0;
foreach ($positions as $br => $list) foreach ($list as [$dept, $pos, $count]) for ($i = 0; $i < $count; $i++) {
    $basic = ['Store Manager' => 165000, 'Accountant' => 140000, 'Procurement Officer' => 110000, 'Cashier' => 62000, 'Sales Assistant' => 55000, 'CS Executive' => 70000, 'Storekeeper' => 60000, 'Driver' => 65000][$pos];
    $bid = $br === 'cmb' ? 1 : $B[$br];
    $emps[] = [ins('employees', ['emp_no' => 'ABC' . sprintf('%03d', ++$e), 'branch_id' => $bid, 'full_name' => pick($first) . ' ' . pick($last), 'department' => $dept, 'position' => $pos, 'phone' => '077 ' . mt_rand(1000000, 9999999), 'basic_salary' => $basic, 'allowance' => round($basic * 0.12, -2), 'joined_date' => $day(-mt_rand(120, 1500))]), $bid, $basic];
}
$sat = strtotime(date('N') >= 6 ? 'today' : 'next saturday');
foreach ($emps as $i => [$id, $bid]) {
    for ($d = -30; $d < 0; $d++) { if (date('N', strtotime($day($d))) == 7 && $i % 2) continue; $r = mt_rand(1, 100); ins('attendance', ['employee_id' => $id, 'work_date' => $day($d), 'status' => $r <= 90 ? 'present' : ($r <= 95 ? 'late' : ($r <= 97 ? 'absent' : 'leave')), 'check_in' => $r <= 95 ? sprintf('%02d:%02d:00', $r <= 90 ? 8 : 9, mt_rand(30, 59)) : null, 'check_out' => $r <= 95 ? sprintf('18:%02d:00', mt_rand(0, 40)) : null]); }
    for ($d = 0; $d < 14; $d++) {
        $date = $day($d);
        if (((int) date('N', strtotime($date)) + $i) % 7 === 0) continue;
        // This weekend the Kandy store is short-staffed.
        if ($bid === $B['kdy'] && (strtotime($date) === $sat || strtotime($date) === $sat + 86400) && $i % 5 !== 0) continue;
        ins('roster', ['employee_id' => $id, 'branch_id' => $bid, 'work_date' => $date]);
    }
}
ins('leave_requests', ['employee_id' => $emps[11][0], 'from_date' => date('Y-m-d', $sat), 'to_date' => date('Y-m-d', $sat + 86400), 'type' => 'casual', 'reason' => 'Family event', 'status' => 'approved', 'decided_by' => $U['manager.kdy']]);
ins('leave_requests', ['employee_id' => $emps[2][0], 'from_date' => $day(9), 'to_date' => $day(11), 'type' => 'annual', 'reason' => 'Holiday', 'status' => 'pending']);
foreach ([2, 1] as $m) {
    $period = date('Y-m', strtotime("first day of -$m months")); $g = $net = $er = 0; $slips = [];
    foreach ($emps as [$id, , $basic]) { $allow = round($basic * 0.12, -2); $ee = round($basic * 0.08, 2); $n2 = $basic + $allow - $ee; $slips[] = [$id, $basic, $allow, $ee, round($basic * 0.12, 2), round($basic * 0.03, 2), $n2]; $g += $basic + $allow; $net += $n2; $er += $basic * 0.15; }
    $run = ins('payroll_runs', ['period' => $period, 'status' => 'paid', 'total_gross' => $g, 'total_net' => $net, 'total_employer' => $er, 'created_by' => $U['finance'], 'paid_at' => date('Y-m-d', strtotime("$period-28"))]);
    foreach ($slips as $s) ins('payslips', ['run_id' => $run, 'employee_id' => $s[0], 'basic' => $s[1], 'allowance' => $s[2], 'epf_employee' => $s[3], 'epf_employer' => $s[4], 'etf' => $s[5], 'net_pay' => $s[6]]);
}

// ---------------- Cash shifts ----------------
$openShift = function (int $user, int $branch, string $opened, float $float = 25000) use ($pdo) {
    $id = ins('cash_shifts', ['cashier_id' => $user, 'branch_id' => $branch, 'opening_balance' => $float, 'opened_at' => $opened]);
    $pdo->prepare("UPDATE sales SET shift_id = ? WHERE cashier_id = ? AND branch_id = ? AND DATE(sale_date) = DATE(?)")->execute([$id, $user, $branch, $opened]);
    return $id;
};
$openShift($U['cashier.cmb'], 1, $day(-1) . ' 08:45:00');                 // left open: needs reconciliation
$openShift($U['cashier.kdy'], $B['kdy'], date('Y-m-d') . ' 08:40:00');
ins('shift_movements', ['shift_id' => 1, 'type' => 'paid_out', 'amount' => 3500, 'reason' => 'Courier payment', 'created_by' => $U['cashier.cmb']]);

// ---------------- Customer balances, loyalty, returns, tickets ----------------
foreach (array_slice($regular, 0, 8) as $i => $c) {
    $amt = mt_rand(15, 120) * 1000;
    $pdo->prepare('UPDATE customers SET credit_balance = ?, credit_limit = 200000 WHERE id = ?')->execute([$amt, $c]);
    ins('customer_ledger', ['customer_id' => $c, 'branch_id' => 1, 'type' => 'credit_sale', 'amount' => $amt, 'balance_after' => $amt, 'note' => 'Credit purchase', 'created_at' => $day(-mt_rand(10, 70)) . ' 12:00:00']);
}
$pdo->exec("UPDATE customers c SET loyalty_points = IF(loyalty_member = 1, LEAST(900, FLOOR(COALESCE((SELECT SUM(total_amount) FROM sales s WHERE s.customer_id = c.id AND s.sale_date > NOW() - INTERVAL 90 DAY), 0) / 1000)), 0)");
$pdo->exec("INSERT INTO loyalty_transactions (customer_id, type, points, balance_after, note) SELECT id, 'adjust', loyalty_points, loyalty_points, 'Opening balance' FROM customers WHERE loyalty_points > 0");
$retSales = $pdo->query("SELECT s.id, s.branch_id, s.customer_id, si.id AS item, si.variant_id, si.unit_price, si.unit_cost, si.line_total / si.quantity AS v FROM sales s JOIN sale_items si ON si.sale_id = s.id JOIN product_variants pv ON pv.id = si.variant_id WHERE s.sale_date > NOW() - INTERVAL 25 DAY AND s.customer_id IS NOT NULL AND pv.id IN ({$N['Power Blender 600W']}, {$N['Electric Iron']}, {$N['Beard Trimmer']}) ORDER BY s.sale_date DESC LIMIT 6")->fetchAll();
foreach ($retSales as $i => $r) {
    $pending = $i === 0;
    $rid = ins('sale_returns', ['sale_id' => $r['id'], 'branch_id' => $r['branch_id'], 'customer_id' => $r['customer_id'], 'return_number' => 'RET-' . sprintf('%06d', $i + 1), 'status' => $pending ? 'pending' : 'processed', 'return_type' => 'refund', 'total_amount' => $r['v'], 'cost_amount' => $r['unit_cost'], 'refund_amount' => $r['v'], 'refund_method' => 'cash', 'reason' => pick(['Defective / not working', 'Damaged item', 'Customer changed mind']), 'created_by' => $U['service'], 'approved_by' => $pending ? null : $U['admin'], 'approved_at' => $pending ? null : date('Y-m-d H:i:s', time() - 86400 * $i)]);
    ins('sale_return_items', ['return_id' => $rid, 'sale_item_id' => $r['item'], 'variant_id' => $r['variant_id'], 'quantity' => 1, 'unit_price' => $r['unit_price'], 'unit_cost' => $r['unit_cost'], 'line_total' => $r['v'], 'item_condition' => $i < 3 ? 'inspection' : 'resellable']);
    if (!$pending) { $pdo->exec("UPDATE sale_items SET returned_qty = 1 WHERE id = {$r['item']}"); $pdo->exec("UPDATE sales SET status = 'partially_refunded' WHERE id = {$r['id']}"); if ($i < 3) { ins('return_inspections', ['return_id' => $rid, 'variant_id' => $r['variant_id'], 'branch_id' => $r['branch_id'], 'quantity' => 1]);
        $pdo->exec("UPDATE branch_stock SET damaged_qty = damaged_qty + 1 WHERE variant_id = {$r['variant_id']} AND branch_id = {$r['branch_id']}"); $pdo->exec("UPDATE product_variants SET damaged_qty = damaged_qty + 1 WHERE id = {$r['variant_id']}"); } }
}
foreach ([['complaint', 'high', 'open', 'Blender motor stopped after three days', -2, 1], ['warranty', 'normal', 'in_progress', 'TV remote sensor not responding', 2, 2], ['repair', 'normal', 'waiting', 'Washing machine drain pump noise', -1, 3], ['enquiry', 'low', 'open', 'Bulk order price for office kettles', 4, 4], ['complaint', 'urgent', 'open', 'Online order arrived with a dented fridge door', 0, 5], ['warranty', 'normal', 'resolved', 'Fan speed control replaced', -8, 6]] as $i => [$type, $pri, $st, $sub, $due, $ci])
    ins('support_tickets', ['ticket_number' => 'TKT-' . sprintf('%06d', $i + 1), 'branch_id' => 1, 'customer_id' => $regular[$ci * 3], 'type' => $type, 'priority' => $pri, 'status' => $st, 'subject' => $sub, 'description' => $sub . '. Reported by phone.', 'assigned_to' => $U['service'], 'due_date' => $day($due), 'created_by' => $U['service'], 'resolved_at' => $st === 'resolved' ? date('Y-m-d H:i:s') : null]);
ins('campaigns', ['name' => 'Kitchen appliance owners: accessories', 'segment' => 'category', 'segment_param' => 'Kitchen Appliances', 'channel' => 'sms', 'message' => 'Hi {name}, complete your kitchen with 10% off accessories this week at ABC Retail.', 'audience_count' => 60, 'created_by' => $U['marketing']]);
ins('tasks', ['branch_id' => 1, 'title' => 'Verify Colombo damaged-stock shelf', 'assigned_to' => $U['manager.cmb'], 'due_date' => $day(1), 'created_by' => $U['admin']]);

// ---------------- Open customer orders ----------------
// Continue the invoice/order numbering after the seeded history.
foreach ($seq as $br => $last1) $pdo->prepare('INSERT INTO document_sequences (seq_key, next_value) VALUES (?,?) ON DUPLICATE KEY UPDATE next_value = VALUES(next_value)')->execute([$br === 1 ? 'sales' : "sales:$br", $last1 + 1]);
foreach ([['purchase_orders:' . $B['whs'], $poSeq + 1], ['goods_received_notes:' . $B['whs'], $grnSeq + 1], ['sale_returns', count($retSales) + 1], ['support_tickets', 7]] as [$k, $v])
    $pdo->prepare('INSERT INTO document_sequences (seq_key, next_value) VALUES (?,?) ON DUPLICATE KEY UPDATE next_value = VALUES(next_value)')->execute([$k, $v]);
$pdo->commit();

$_SESSION['user'] = ['id' => $U['service'], 'role' => 'customer_service', 'branch_id' => 1, 'all_branches' => 1, 'full_name' => 'Fathima Rizna'];
$flow = ['confirmed' => [], 'picking' => ['start_picking'], 'packed' => ['start_picking', 'pack'], 'ready_for_pickup' => ['start_picking', 'pack', 'ready'], 'dispatched' => ['start_picking', 'pack', 'dispatch'], 'delivered' => ['start_picking', 'pack', 'dispatch', 'deliver'], 'cancelled' => ['cancel']];
$stockable = ['Power Blender 600W', 'Stand Fan 16"', 'Electric Iron', 'Spin Mop Bucket Set', 'Wireless Earbuds', 'Bluetooth Speaker Mini', 'Herbal Shampoo 400 ml', 'Aloe Face Wash 150ml', 'Non-stick Pan Set (3 pc)', 'Smart TV 32"', 'Android Smartphone A15'];
$states = ['confirmed', 'confirmed', 'confirmed', 'confirmed', 'confirmed', 'confirmed', 'picking', 'picking', 'packed', 'packed', 'dispatched', 'dispatched', 'delivered', 'delivered', 'cancelled', 'confirmed'];
foreach ($states as $i => $state) {
    $c = $regular[40 + $i]; $pickup = $i % 5 === 4;
    $pdo->beginTransaction();
    $oid = create_order($pdo, ['channel' => pick(['online', 'online', 'whatsapp', 'social']), 'customer_id' => $c, 'fulfilment_type' => $pickup ? 'pickup' : 'delivery', 'branch_id' => $pickup ? 1 : $B['whs'], 'pickup_branch_id' => $pickup ? 1 : null,
        'payment_method' => pick(['card', 'cod', 'bank_transfer']), 'paid' => $i % 3 !== 0, 'due_date' => $day([0, 1, 1, 1, 2, -1, 0, 1, 1, 0, -1, 2, -3, -4, 1, 3][$i]), 'items' => [['variant_id' => $N[$stockable[$i % count($stockable)]], 'qty' => 1 + $i % 2], ['variant_id' => $N[$stockable[($i + 4) % count($stockable)]], 'qty' => 1]]]);
    $steps = $flow[$state]; if ($pickup && in_array('dispatch', $steps, true)) $steps = ['start_picking', 'pack', 'ready', 'collect'];
    foreach ($steps as $s) order_transition($pdo, $oid, $s, $s === 'dispatch' ? ['courier' => 'Domex Express', 'tracking_no' => 'DX' . (88000 + $oid)] : []);
    $pdo->commit();
}
// Kettle pre-orders reserve stock; a washing machine wanted at Kandy cannot be fulfilled there.
$pdo->beginTransaction();
create_order($pdo, ['channel' => 'online', 'customer_id' => $regular[90], 'branch_id' => 1, 'fulfilment_type' => 'pickup', 'pickup_branch_id' => 1, 'payment_method' => 'card', 'paid' => true, 'due_date' => $day(1), 'items' => [['variant_id' => $K, 'qty' => 5]]]);
$wm = create_order($pdo, ['channel' => 'online', 'customer_id' => $regular[91], 'branch_id' => $B['kdy'], 'fulfilment_type' => 'pickup', 'pickup_branch_id' => $B['kdy'], 'payment_method' => 'card', 'paid' => true, 'due_date' => $day(2), 'items' => [['variant_id' => $N['Washing Machine 7kg'], 'qty' => 1]]]);
$pdo->commit();
// Transfers in progress
$pdo->beginTransaction();
$_SESSION['user'] = ['id' => $U['warehouse'], 'role' => 'warehouse', 'branch_id' => $B['whs'], 'all_branches' => 0, 'full_name' => 'Chamara Dissanayake'];
$tr = create_stock_transfer($pdo, $B['whs'], $B['gal'], [['variant_id' => $N['Stand Fan 16"'], 'qty' => 12]], 'Weekly restock');
$pdo->exec("UPDATE stock_transfers SET created_at = NOW() - INTERVAL 3 DAY WHERE id = $tr");
request_stock_transfer($pdo, 1, $B['kdy'], [['variant_id' => $N['Smart TV 32"'], 'qty' => 3]], 'Kandy display and sales stock');
$pdo->commit();
unset($_SESSION['user']);
$pdo->exec('UPDATE outbox SET status = "sent", sent_at = NOW() - INTERVAL 1 DAY');
$pdo->exec('TRUNCATE activity_log');
gl_sync();
// Opening inventory brought into the books so the ledger agrees with the stock on hand.
$acc = account_ids();
$gap = round((float) $pdo->query('SELECT SUM(stock_qty * cost_price + damaged_qty * cost_price) FROM branch_stock')->fetchColumn()
    - (float) $pdo->query("SELECT COALESCE(SUM(debit - credit),0) FROM journal_lines WHERE account_id = {$acc['1200']}")->fetchColumn(), 2);
if (abs($gap) > 1) {
    $je = ins('journal_entries', ['entry_date' => $day(-366), 'ref_type' => 'opening', 'ref_id' => 1, 'memo' => 'Opening inventory', 'branch_id' => 1]);
    ins('journal_lines', ['entry_id' => $je, 'account_id' => $acc[$gap > 0 ? '1200' : '3000'], 'debit' => abs($gap), 'credit' => 0]);
    ins('journal_lines', ['entry_id' => $je, 'account_id' => $acc[$gap > 0 ? '3000' : '1200'], 'debit' => 0, 'credit' => abs($gap)]);
}

printf("Done in %.1fs. Sales %d, products %d, customers %d.\n", microtime(true) - $t0, $pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn(), $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn(), $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn());
echo "Sign in: admin / admin123   (staff accounts use Demo@1234, e.g. manager.kdy, procurement, finance, cashier.cmb)\n";
