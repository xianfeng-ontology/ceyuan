<?php
/**
 * 鲜锋 · 引擎互访安全配置（跨服务器共享机密，HMAC 签名鉴权）
 *
 * 2026-11-11 拆分部署改造：
 *   · 密钥优先取系统外 D:/wnmp/config/cross-sso.ini（两端必须一致），
 *     其次 env XF_ENGINE_SECRET，最后才回落到单机时代的默认值；
 *   · peers 段给既有跨引擎客户端提供对端基址，不再依赖硬编码 8082；
 *   · 既有签名格式（X-Sig-*）与全部验签端点零改动。
 * ⚠️ 本文件不存密钥明文，勿提交版本库。
 */

require_once __DIR__ . '/../core/CrossSso.php';

$env = static function (string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
};

$legacySecret = $env('XF_ENGINE_SECRET', '');
$secret = $legacySecret !== '' ? $legacySecret
        : (CrossSso::enabled() ? CrossSso::secret() : '');

$peers = [];
foreach (['zhiwei', 'ceyuan'] as $pk) {
    $b = CrossSso::base($pk);
    if ($b !== '') $peers[$pk] = $b;
}

return [
    'enabled' => true,
    'secret'  => $secret,
    'ttl'     => 300,
    'peers'   => $peers,
    // 统一 AI 网关地址（模型池智能路由 · env 可覆盖 XF_GATEWAY_BASE）
    'gateway_base' => $env('XF_GATEWAY_BASE', 'http://127.0.0.1:8080/api/ai-gateway/v1'),

    /**
     * 🔓 跨引擎只读页白名单（2026-09-17 掘其用 · 方案三 S1 · 老路裁定）
     * 机制：他引擎带 EngineAuth 签名（**仅后端到后端，签名绝不下发浏览器**）请求本引擎页面时，
     *       命中本白名单 ⇒ 放行【只读态】；未命中 / 无签名 ⇒ 行为**零变化**（仍走原 session 登录闸）。
     * 口径（老路 2026-09-17 三裁）：①签名仅引擎间 ②只放公共只读内容（不做行级过滤）③留痕只记首次/异常。
     * 🔒 安全默认：**空数组 = 谁都不许**（宁缺勿滥；要开哪页显式加）。
     * 配置方式：**改本表即生效，无需改代码**（B.10.2 一切皆可配置）。
     * 键 = 对外路径；值 = 该页文件（相对本引擎根）。
     */
    'cross_read_pages' => [
        // '/category-builder' => 'category-builder.php',   /* 示例：本体中心（S2 做只读态渲染后再开） */
    ],

    /** 跨引擎只读通道留痕策略（老路裁 Q3：只记首次/异常，不逐次刷痕） */
    'cross_read_log' => 'first',   /* first | always | off */
];
