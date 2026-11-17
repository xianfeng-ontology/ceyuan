<?php
/** 鲜锋 · 对接适配器（AI 读文档生成 · 人工确认 · 自动执行）
 * 源系统：SAP S4HANA 物料主数据（鉴权：api_key）| 生成：IntegrationBrainService
 */
$base  = getenv('XF_RAW_SAP S4HANA 物料主数据_BASE') ?: 'https://sandbox.api.sap.com/s4hanacloud';
/* 湖文件名统一 sanitize（与 core/ErpConnector::rawLake 一致，防双湖漂移） */
$rawDb = __DIR__ . '/../../data/raw/' . preg_replace('/[^A-Za-z0-9_\-]/u', '_', basename('SAP S4HANA 物料主数据')) . '.db';
@mkdir(dirname($rawDb), 0777, true);
$pdo = new PDO('sqlite:' . $rawDb);
$pdo->exec('CREATE TABLE IF NOT EXISTS raw_payload (id INTEGER PRIMARY KEY AUTOINCREMENT, endpoint TEXT, method TEXT, payload TEXT, fetched_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
$endpoints = [
    ['GET', '/sap/opu/odata/sap/API_PRODUCT_SRV/A_Product', 'LastChangeDateTime', 'datetimeoffset'],
    ['GET', '/sap/opu/odata/sap/API_PRODUCT_SRV/A_ProductDescription', '', 'string'],
    ['GET', '/sap/opu/odata/sap/API_PRODUCT_SRV/A_ProductSales', '', 'string'],
    ['GET', '/sap/opu/odata/sap/API_PRODUCT_SRV/A_ProductProcurement', '', 'string'],
];
$rows = 0;
foreach ($endpoints as [$method, $path, $incrKey, $incrType]) {
    /* 增量同步：断点存在且端点配了增量键 → 自动附加 $filter（只拉断点之后变更的数据） */
    if ($method === 'GET' && $incrKey !== '') {
        try {
            $bpSt = $pdo->query('SELECT val FROM sync_breakpoint WHERE kind=\'last_run\' ORDER BY id DESC LIMIT 1');
            $bp = $bpSt ? (string) $bpSt->fetchColumn() : '';
            if ($bp !== '') {
                $sep = strpos($path, '?') === false ? '?' : '&';
                /* 字面量语法：datetimeoffset → datetimeoffset'..'（SAP OData DateTimeOffset）；string → 裸值（泛用 REST） */
                $lit = $incrType === 'datetimeoffset' ? "datetimeoffset'" . $bp . "'" : "'" . $bp . "'";
                $path .= $sep . '$filter=' . $incrKey . ' gt ' . $lit;
            }
        } catch (Throwable $e) {}
    }
    // API Key 鉴权（key 从环境变量或 D:/wnmp/config/*.env 读取，不落代码/库）
    $xfEnv = [];
    foreach (glob('D:/wnmp/config/*.env') ?: [] as $__f) {
        foreach (file($__f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $__l) {
            $__l = trim($__l);
            if ($__l === '' || $__l[0] === '#') { continue; }
            $__p = explode('=', $__l, 2);
            if (count($__p) === 2) { $xfEnv[trim($__p[0])] = trim($__p[1]); }
        }
    }
    $headers = ['Accept: application/json', 'APIKey: ' . (getenv('XF_RAW_API_KEY') ?: ($xfEnv['XF_RAW_API_KEY'] ?? ''))];
    $curlExtras = [CURLOPT_ENCODING => 'gzip, deflate'];
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    foreach ($curlExtras ?? [] as $ck => $cv) { curl_setopt($ch, $ck, $cv); }  /* PHP8.5 array_merge 选项数组有 bug → 逐个设置 */
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, '{}'); }
    $body = curl_exec($ch);
    if ($body === false) { continue; }
    $st = $pdo->prepare('INSERT INTO raw_payload (endpoint, method, payload) VALUES (?,?,?)');
    $st->execute([$path, $method, mb_substr($body, 0, 5000000)]);
    $rows++;
}
echo json_encode(['ok' => true, 'rows' => $rows, 'raw_db' => $rawDb], JSON_UNESCAPED_UNICODE);