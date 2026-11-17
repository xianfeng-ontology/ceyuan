<script src="/assets/toast.js"></script>
<?php
/* 🧬 主数据模式渲染器（老路 2026-08-13 定版布局 · 2026-08-14 分类引用动态级联化）
   布局五段：①信息条（编码/名称/状态恒在，不随页签切换）②分类引用条（动态级联 = 本体树引用，不限层数，
   选父级自动出子级可挂到最底层；每级 ℹ️ 分类画像弹窗——路径/描述/特征字段/实例；完整路径存 cat_path JSON）
   ③8 业务域页签（横向切换）④页签内 = 分组卡片（f-grid 响应式 4/2/1 + 等高，可含 subtable 子表控件）
   ⑤底部操作栏（取消编辑 / 保存 / 提交审批 / 版本）
   由 form.php design_mode=master 分支调用；数据保存/编码/审批走 form.php 通用逻辑（GET 无副作用、prepared statement）。
   layout.master 结构：
   {
     "info": {"fields": ["code","name",...]},
     "category": {"ont":"mat","lv1":"cat_lv1","prefix":"cat_lv"},  // prefix 可选，缺省从 lv1 去尾数字推导
     "tabs": [{"key":"base","label":"全域主档","groups":[{"title":"分组名","fields":[控件定义...]}]}]
   }
*/
require_once __DIR__ . '/smart-entry.php';
require_once __DIR__ . '/voice-assistant.php';
if (!class_exists('MasterRender', false)) {

class MasterRender
{
    /** 业务域统一命名（老路 2026-08-14：系统整体风格「中文(域缩写)」——9 大业务域规范）
        key → 规范显示名；所有主数据页签按此统一，克隆/新增自动生效 */
    public const DOMAIN_LABELS = [
        'base' => '通用(TY)', 'rd' => '研发(RD)', 'scm' => '采购(PO)', 'wh' => '仓储(MM)',
        'qc' => '质量(QM)', 'mfg' => '生产(PP)', 'sales' => '销售(SD)', 'fin' => '财务(FC)',
        'hr' => '人力(HR)', 'bs' => '系统(BS)',
        'ty' => '通用(TY)', 'rd2' => '研发(RD)', 'po' => '采购(PO)', 'mm' => '仓储(MM)',
        'qm' => '质量(QM)', 'pp' => '生产(PP)', 'sd' => '销售(SD)', 'fc' => '财务(FC)',
    ];

    /** 业务域规范显示名（key → 「中文(缩写)」；无映射回退 layout 原名） */
    public static function domainLabel(string $key, string $fallback = ''): string
    {
        return self::DOMAIN_LABELS[$key] ?? ($fallback !== '' ? $fallback : $key);
    }

    /** 主数据专属 CSS —— 🎨 FD-S2（颜如栅 2026-09-13）· U10/RS-b 链收敛：
        【改前】本方法串出 `master-render.css + SmartEntry::css() + VoiceAssistant::css()`，
               而 form.php 的 master 分支 head 只引 controls/form-main ⇒ 缺 app-frame / app-modal 两环。
        【改后】引用链的**唯一顺序**统一由调用方 head 声明（v2 第 23 篇 铁律一 L513-514）：
               `app-frame → app-modal → center-common → 页面专属 css(master-render) → smart-entry`。
               本方法只负责【尾部两环】`smart-entry.css`（SmartEntry::css()）+ `voice-assistant.css`，
               它们必须殿后 ⇒ 留在 body 开头调用点输出，与 head 顺序衔接后仍为契约序。
        🔴 不在此重复引 `master-render.css`（head 已引；重复引 = 冗余请求 + 破坏"唯一事实源"口径）。
        🔴 2026-09-13 颜如栅（S1V-T1）保留条款：版本号一律 `filemtime` —— 写死令牌会导致
           【改完 CSS 浏览器仍命中旧缓存】（实测曾把已修好的样式回退成坏样式 = 假修复）。 */
    public static function css(): string
    {
        return SmartEntry::css() . "\n" . VoiceAssistant::css();
    }

    /** 动态加载字段定义（master_field_defs → tab_key → group_title → 控件数组）
        元数据自增长：字段配置在表里渲染时实时读取；AI 推荐字段 = 往表写一行即生效 */
    public static function loadFields(PDO $pdo, string $code): array
    {
        static $cache = [];
        if (isset($cache[$code])) { return $cache[$code]; }
        $st = $pdo->prepare('SELECT * FROM master_field_defs WHERE master_code=? AND status="active" ORDER BY sort_order');
        $st->execute([$code]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $ctl = [
                'type' => (string) ($f['input_type'] ?: 'text'),
                'name' => (string) $f['field_name'],
                'label' => (string) $f['field_label'],
                'width' => (string) ($f['width'] ?: '1/4'),
            ];
            $opts = json_decode((string) ($f['enum_options'] ?? ''), true);
            if (is_array($opts) && $opts) {
                /* subtable 类型：enum_options 是子表配置（columns/table/汇总等），不是选项列表（修复 2026-08-14：误当 select options 解析致 string+int fatal） */
                if (($f['input_type'] ?? '') === 'subtable') {
                    $ctl['columns'] = (array) ($opts['columns'] ?? []);
                    foreach (['table', 'max_height', 'page_size', 'sum_pos', 'row_height', 'max_rows', 'required'] as $sk) {
                        if (isset($opts[$sk])) { $ctl[$sk] = $opts[$sk]; }
                    }
                } else {
                    /* 枚举结构化四项（老路 2026-08-14：值/名/说明/排序——人和 AI 都理解）
                       兼容旧格式字符串数组 → 自动补全对象；desc 渲染为 option title（悬停即见说明） */
                    $ctl['options'] = array_map(function ($o, $i) {
                        if (is_array($o)) {
                            $desc = (string) ($o['desc'] ?? '');
                            if ($desc !== '') { $o['title'] = $desc; }
                            return $o;
                        }
                        return ['value' => (string) $o, 'label' => (string) $o, 'desc' => '', 'sort' => $i + 1];
                    }, $opts, array_keys($opts));
                }
            }
            if ((int) $f['required']) { $ctl['required'] = 1; }
            if ($f['fill_type'] !== 'manual' && $f['fill_type'] !== '') {
                $ctl['readonly'] = 1;
                $ctl['sync'] = (string) ($f['sync_source'] ?: ($f['fill_type'] === 'api' ? 'API 接口' : '业务汇总'));
            }
            $out[(string) $f['tab_key']][(string) $f['group_title']][] = $ctl;
        }
        $cache[$code] = $out;
        return $out;
    }

    /** SmartEntry 可写字段清单：master_field_defs 手工可写字段 + 信息条恒在字段（code/name 等）——供语音拆填/提取录入勾选，按业务域页签分组 */
    public static function smartFields(PDO $pdo, string $code, array $layout = []): array
    {
        $st = $pdo->prepare("SELECT field_name, field_label, input_type, tab_key, enum_options FROM master_field_defs WHERE master_code=? AND status='active' AND fill_type IN ('manual','') AND input_type IN ('text','number','select','date','textarea','tel','email','subtable') ORDER BY sort_order");
        $st->execute([$code]);
        $out = [];
        $subs = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $ft = (string) $f['input_type'];
            if ($ft === 'subtable') {
                /* 子表结构单独归入 subs（模板 sub 用：列定义给 LLM 组织明细） */
                $subs[] = [
                    'name' => (string) $f['field_name'],
                    'label' => (string) ($f['field_label'] ?: $f['field_name']),
                    'enum_options' => (string) ($f['enum_options'] ?? ''),
                ];
                continue;
            }
            $item = [
                'name' => (string) $f['field_name'],
                'label' => (string) ($f['field_label'] ?: $f['field_name']),
                'type' => $ft,
                'g' => self::domainLabel((string) ($f['tab_key'] ?? '')),
            ];
            /* 枚举样例（select 字段）：调出来给 LLM 语义匹配（老路 2026-08-18：枚举字段样例从后台调出来放到模板里） */
            $eo = trim((string) ($f['enum_options'] ?? ''));
            if ($ft === 'select' && $eo !== '' && $eo !== '[]') {
                $ej = json_decode($eo, true);
                if (is_array($ej) && $ej !== [] && isset($ej[0]) && !is_array($ej[0])) {
                    $item['enum_options'] = json_encode(array_values(array_filter(array_map('strval', $ej))), JSON_UNESCAPED_UNICODE);
                }
            }
            $out[] = $item;
        }
        /* 信息条恒在字段（code/name 等，定义在 layout.controls 不在字段表——否则提取/语音选不到它们） */
        foreach ((array) ($layout['master']['info']['fields'] ?? []) as $ifk) {
            $ictl = (array) ($layout['controls'][$ifk] ?? []);
            if (!$ictl) { continue; }
            $ift = (string) ($ictl['type'] ?? 'text');
            if (!in_array($ift, ['text', 'number', 'select', 'date', 'textarea', 'tel', 'email'], true)) { continue; }
            $out[] = ['name' => (string) $ifk, 'label' => (string) ($ictl['label'] ?? $ifk), 'type' => $ift, 'g' => '信息条'];
        }
        if ($subs) { $out['__subs__'] = $subs; }
        return $out;
    }

    /** 🔖 个人默认枚举选项（千人千面 · 老路 2026-08-18：enum_personal 按 user_key+master_code+field 隔离，use_count 降序）
     *  小八核验 2026-08-18：渲染侧必须带 master_code 过滤——否则多张主数据表同名字段会串台 */
    public static function myEnumOptions(\PDO $pdo, string $code, string $field): array
    {
        $u = $_SESSION['portal_user'] ?? null;
        if (!$u) { return []; }
        $uk = (string) ($u['username'] ?? (string) ($u['id'] ?? '0'));
        try {
            $st = $pdo->prepare('SELECT value, label, use_count FROM enum_personal WHERE user_key=? AND master_code=? AND field_name=? ORDER BY use_count DESC, id DESC LIMIT 12');
            $st->execute([$uk, $code, $field]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return []; /* 表未建/异常 → 无个人选项，不阻断 */
        }
    }

    /** 左侧列表（经典主数据管理：左列表查询 → 右表单编辑；搜索/导航/新增/状态） */
    public static function listHtml(PDO $pdo, array $form, int $curId = 0, string $q = '', string $fType = '', string $fStatus = ''): string
    {
        $sql = 'SELECT id, data_json, created_at FROM generic_records WHERE entity=?';
        $args = [$form['entity']];
        if ($q !== '') {
            $sql .= " AND (json_extract(data_json, '$.code') LIKE ? OR json_extract(data_json, '$.name') LIKE ?)";
            $args[] = '%' . $q . '%'; $args[] = '%' . $q . '%';
        }
        if ($fType !== '') { $sql .= " AND json_extract(data_json, '$.material_type')=?"; $args[] = $fType; }
        if ($fStatus !== '') { $sql .= " AND json_extract(data_json, '$.status')=?"; $args[] = $fStatus; }
        $sql .= ' ORDER BY id DESC LIMIT 100';
        $st = $pdo->prepare($sql); $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        /* 类型枚举（从字段定义读，可自定义——字段设计三问③）· P0#5 修复 2026-08-18：字符串拼接→prepared statement */
        $types = [];
        $mtSt = $pdo->prepare("SELECT enum_options FROM master_field_defs WHERE master_code=? AND field_name='material_type'");
        $mtSt->execute([(string) ($form['code'] ?? '')]);
        foreach ($mtSt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $types = json_decode((string) ($r['enum_options'] ?? '[]'), true) ?: [];
        }
        $stOpt = function (string $v, string $cur): string { return '<option value="' . je($v) . '"' . ($v === $cur ? ' selected' : '') . '>' . je($v) . '</option>'; };
        $out = '<div class="ms-list">'
            . '<div class="ms-lhead">'
            . '<span class="ms-lt">' . je((string) ($form['name'] ?: '主数据')) . ' · ' . count($rows) . ' 条</span>'
            . '<a class="btn btn-p" style="padding:5px 14px;font-size:12px" href="/form.php?f=' . je((string) ($form['code'] ?? '')) . '">＋ 新增</a>'
            . '</div>'
            . '<form method="get" action="/form.php" class="ms-search">'
            . '<input type="hidden" name="f" value="' . je((string) ($form['code'] ?? '')) . '">'
            . '<input class="inp" type="search" name="q" value="' . je($q) . '" placeholder="搜索编码 / 名称…">'
            . '<button class="btn gray" type="submit" style="padding:6px 12px;font-size:12px">🔍</button>'
            . '</form>'
            . '<div class="ms-filters">'
            . '<select name="ft" onchange="this.form.submit()"><option value="">类型·全部</option>' . implode('', array_map(fn ($v) => $stOpt($v, $fType), $types)) . '</select>'
            . '<select name="fs" onchange="this.form.submit()"><option value="">状态·全部</option>' . $stOpt('pending', $fStatus) . $stOpt('approved', $fStatus) . $stOpt('rejected', $fStatus) . '</select>'
            . '</div>';
        if (!$rows) {
            $out .= '<div class="ms-empty">暂无记录，点「＋ 新增」开始创建</div>';
        } else {
            $out .= '<div class="ms-items">';
            foreach ($rows as $r) {
                $d = json_decode((string) ($r['data_json'] ?? '[]'), true) ?: [];
                $code = (string) ($d['code'] ?? ''); $name = (string) ($d['name'] ?? '');
                $type = (string) ($d['material_type'] ?? ($d['std_category'] ?? ''));
                $status = (string) ($d['status'] ?? 'pending');
                $stCls = $status === 'approved' ? 'ms-ok' : ($status === 'rejected' ? 'ms-no' : 'ms-wa');
                $stTxt = $status === 'approved' ? '已生效' : ($status === 'rejected' ? '已驳回' : '草稿');
                /* 分类路径末级（cat_path JSON → 末级名；人一眼知道挂在哪个分类） */
                $leafCat = '';
                $rawPath = (string) ($d['cat_path'] ?? '');
                if ($rawPath !== '' && str_starts_with($rawPath, '[')) {
                    $pp = json_decode($rawPath, true);
                    if (is_array($pp) && $pp) { $last = end($pp); if (is_array($last) && !empty($last['name'])) { $leafCat = (string) $last['name']; } }
                }
                $meta = $type;
                if ($leafCat !== '') { $meta .= ($meta !== '' ? ' · ' : '') . '🗂 ' . $leafCat; }
                $sel = (int) $r['id'] === $curId ? ' on' : '';
                $out .= '<a class="ms-item' . $sel . '" href="/form.php?f=' . je((string) ($form['code'] ?? '')) . '&edit=' . (int) $r['id'] . '">'
                    . '<span class="ms-code">' . je($code !== '' ? $code : ('#' . (int) $r['id'])) . '</span>'
                    . '<span class="ms-name">' . je($name !== '' ? $name : '（未命名）') . '</span>'
                    . '<span class="ms-meta"><i style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' . je($meta) . '</i><b class="' . $stCls . '">' . $stTxt . '</b></span>'
                    . '</a>';
            }
            $out .= '</div>';
        }
        $out .= '</div>';
        return $out;
    }

    public static function render(PDO $pdo, array $form, array $layout, array $data, $editRec, array $ctx): string
    {
        $master = (array) ($layout['master'] ?? []);
        $code = (string) ($ctx['code'] ?? '');
        $ONT_RO = !empty($ctx['ont_ro']);
        $flowId = (int) ($form['flow_id'] ?? 0);
        /* 🔒 B-3 M1-b（填无漏 2026-09-16）：无审批人告警由 form.php 生成（单一事实源），此处只负责落位 */
        $flowWarn = (string) ($ctx['flow_warn'] ?? '');
        $out = self::css();

        /* ① 信息条 */
        $recordId = (int) ($ctx['record_id'] ?? 0);
        $out .= '<div class="mi-bar">';
        foreach ((array) ($master['info']['fields'] ?? []) as $fk) {
            $ctl = (array) ($layout['controls'][$fk] ?? []);
            if (!$ctl) { continue; }
            $ctl['id'] = (string) ($ctl['name'] ?? $fk);
            $v = (string) ($data[$fk] ?? '');
            $out .= '<div class="mi-item">' . FormControls::render($ctl['type'] ?? 'text', $ctl, $v) . '</div>';
        }
        if ($recordId > 0) {
            $out .= '<button type="button" class="btn ms-ai-btn" onclick="openAiDlg()">🤖 AI 解读</button>';
        }
        $out .= '</div>';

        /* 🎤 智能录入条 → SmartEntry 组件（老路 2026-08-14：语音转写窗 + 拍照/文本提取 + 扫码；三步一律：输入→预览→确认回填） */
        $smartFields = self::smartFields($pdo, (string) ($ctx['code'] ?? ''), $layout);
        $smartSubs = is_array($smartFields['__subs__'] ?? null) ? $smartFields['__subs__'] : [];
        unset($smartFields['__subs__']);
        $out .= SmartEntry::renderBar([
            'form_code' => (string) ($ctx['code'] ?? ''),
            'fields' => $smartFields,
            'subs' => $smartSubs,
            'scan' => true,
            'title' => '智能录入',
        ]);
        $out .= '<script>window.SE_FORM_CODE=' . json_encode((string) ($ctx['code'] ?? ''), JSON_UNESCAPED_UNICODE) . ';</script>';
        /* 🔗 联动回填配置（layout.master.linkage：[{watch,form,by,map}]——选物料自动带出，老路 2026-08-14） */
        $linkage = (array) ($layout['master']['linkage'] ?? []);
        if ($linkage) {
            $out .= '<script>window.SE_LINKAGE=' . json_encode(array_values(array_map(fn ($l) => [
                'watch' => (string) ($l['watch'] ?? ''), 'form' => (string) ($l['form'] ?? ''),
                'by' => (string) ($l['by'] ?? 'code'), 'map' => (array) ($l['map'] ?? []),
            ], $linkage)), JSON_UNESCAPED_UNICODE) . ';</script>';
        }

        /* 拍照识别弹窗 */
        $out .= '<div class="ms-dlg" id="snap_dlg"><div class="d-box">'
            . '<div class="d-t">📷 拍照识别 <button class="d-x" onclick="document.getElementById(\'snap_dlg\').classList.remove(\'on\')">✕</button></div>'
            . '<img class="d-img" id="snap_preview" alt="预览">'
            . '<div class="d-qa"><input id="snap_ask" value="请识别这张图片中的原料信息，输出 JSON">'
            . '<button class="btn btn-p" type="button" onclick="snapRecognize()">🤖 识别</button></div>'
            . '<div id="snap_ans" class="d-ans">点击「识别」，AI 从图片提取原料信息</div>'
            . '</div></div>';

        /* AI 解读弹窗 */
        $out .= '<div class="ms-dlg" id="ai_dlg"><div class="d-box">'
            . '<div class="d-t">🤖 AI 解读（本条主数据） <button class="d-x" onclick="document.getElementById(\'ai_dlg\').classList.remove(\'on\')">✕</button></div>'
            . '<div class="d-qa"><input id="ai_q" placeholder="问：这个原料的保质期要求？能替代哪个原料？">
            <button class="btn btn-p" type="button" onclick="aiAsk()">提问</button></div>'
            . '<div id="ai_ans" class="d-ans">AI 已读取本条记录字段，可提问：用途/标准/关联/替代…</div>'
            . '</div></div>';

        /* ② 分类引用条（动态级联：选父级自动出子级，不限层数——本体树有几层就能挂几层，直到最底层）
           已选路径存 cat_path（JSON 完整路径 [{lv,code,name}]）；兼容旧 lv1/lv2/lv3 数据回退
           start：起始分类编码（老路 2026-08-18：采购申请第一步直接出采购/请购类，不先选业务单据根） */
        $cat = (array) ($master['category'] ?? []);
        $ont = (string) ($cat['ont'] ?? 'mat');
        $f1 = (string) ($cat['lv1'] ?? 'cat_lv1');
        $prefix = (string) ($cat['prefix'] ?? preg_replace('/\d+$/', '', $f1));
        if ($prefix === '') { $prefix = 'cat_lv'; }
        $f2 = (string) ($cat['lv2'] ?? $prefix . '2'); $f3 = (string) ($cat['lv3'] ?? $prefix . '3');
        $start = (string) ($cat['start'] ?? '');
        /* 已选路径：优先 cat_path（新数据），回退 lv1/lv2/lv3（旧数据兼容） */
        $selPath = [];
        $rawPath = trim((string) ($data['cat_path'] ?? ''));
        if ($rawPath !== '' && str_starts_with($rawPath, '[')) {
            $parsed = json_decode($rawPath, true);
            if (is_array($parsed)) {
                foreach ($parsed as $p) {
                    if (is_array($p) && !empty($p['code'])) { $selPath[] = ['lv' => (int) ($p['lv'] ?? count($selPath) + 1), 'code' => (string) $p['code'], 'name' => (string) ($p['name'] ?? '')]; }
                }
            }
        }
        if (!$selPath) {
            $lvIdx = 1;
            foreach ([$f1, $f2, $f3] as $fk) {
                $cv = (string) ($data[$fk] ?? '');
                if ($cv !== '') { $selPath[] = ['lv' => $lvIdx, 'code' => $cv, 'name' => '']; }
                $lvIdx++;
            }
        }
        $pathJson = json_encode($selPath, JSON_UNESCAPED_UNICODE);
        $out .= '<div class="mc-bar" data-ont="' . je($ont) . '" data-prefix="' . je($prefix) . '"' . ($start !== '' ? ' data-start="' . je($start) . '"' : '') . ' data-path="' . je($pathJson) . '">'
            . '<span class="mc-t">分类引用</span>'
            . '<div class="mc-chain" id="mc_chain"></div>'
            . '<input type="hidden" id="mc_path" name="cat_path" value="' . je($pathJson) . '">'
            . '<span class="mc-tip">按本体分类树动态级联 · 逐级可挂到最底层 · 每级 ℹ️ 查看分类画像（特征/实例），选择后自动挂接分类特征</span>'
            . '</div>';

        /* ③④ 业务域页签 + 面板（分组卡片，字段来自 master_field_defs 动态加载——元数据自增长） */
        $tabs = (array) ($master['tabs'] ?? []);
        $fieldMap = self::loadFields($pdo, (string) ($ctx['code'] ?? ''));
        if ($tabs) {
            $tabsHtml = ''; $panels = '';
            foreach ($tabs as $i => $tab) {
                $key = (string) ($tab['key'] ?? 'tab' . $i);
                $label = self::domainLabel($key, (string) ($tab['label'] ?? $key)); /* 业务域统一命名：中文(缩写) */
                $tabsHtml .= '<button type="button" class="mt-tab' . ($i === 0 ? ' on' : '') . '" data-tab="' . je($key) . '">' . je($label) . '</button>';
                $groups = '';
                foreach ((array) ($fieldMap[$key] ?? []) as $gTitle => $fieldCtrls) {
                    $cells = '';
                    foreach ($fieldCtrls as $ctl) {
                        $nm = (string) ($ctl['name'] ?? '');
                        if ($nm === '') { continue; }
                        $ctl['id'] = $nm;
                        /* 宽度/等高语义（与表单页一致）：subtable/richtext 整行，textarea 默认 2×2 */
                        $wCls = ['1/1' => 'w-full', '1/2' => 'w-2', '2/3' => 'w-3', '3/4' => 'w-3', '1/3' => 'w-1', '1/4' => 'w-1'][(string) ($ctl['width'] ?? '')] ?? 'w-1';
                        $hCls = '';
                        if (in_array($ctl['type'] ?? '', ['subtable', 'richtext', 'table_grid', 'signature', 'image', 'file'], true) && !isset($ctl['width'])) { $wCls = 'w-full'; }
                        if (in_array($ctl['type'] ?? '', ['textarea', 'richtext'], true) && $wCls !== 'w-full') { $hCls = ' h-2'; }
                        $v = (string) ($data[$nm] ?? '');
                        /* 子表回显：行数据存 _subs（老路 2026-08-15：修复主数据详情子表从未回显的 bug） */
                        if (($ctl['type'] ?? '') === 'subtable') {
                            $subRows = $data['_subs'][$nm] ?? [];
                            $v = is_string($subRows) ? $subRows : (is_array($subRows) ? json_encode(array_values($subRows), JSON_UNESCAPED_UNICODE) : '');
                        }
                        $syncTip = (!empty($ctl['readonly']) && !empty($ctl['sync'])) ? '<div class="ms-sync">⏳ ' . je((string) $ctl['sync']) . ' 自动同步 · AI 参考</div>' : '';
                        /* 🔖 个人默认选项注入（千人千面 · 老路 2026-08-18：员工可定义自己的默认选项——个人私有立即生效）
                           个人选项 optgroup 恒在顶部，未命中共享枚举的值也可选可存 */
                        if (($ctl['type'] ?? '') === 'select' && empty($ctl['readonly']) && empty($ONT_RO)) {
                            $myOpts = self::myEnumOptions($pdo, (string) ($ctx['code'] ?? ''), $nm);
                            if ($myOpts) {
                                $myHtml = '<option value="">— 请选择 —</option><optgroup label="⭐ 我的选项（个人）">';
                                foreach ($myOpts as $mo) {
                                    $mv = (string) ($mo['value'] ?? '');
                                    $ml = (string) ($mo['label'] !== '' ? $mo['label'] : $mv);
                                    $selA = ((string) ($data[$nm] ?? '') === $mv) ? ' selected' : '';
                                    $myHtml .= '<option value="' . je($mv) . '"' . $selA . ' title="我的选项 · 用 ' . (int) ($mo['use_count'] ?? 1) . ' 次">' . je($ml) . '</option>';
                                }
                                $myHtml .= '</optgroup>';
                                /* 拼共享枚举（保留原 options 渲染逻辑） */
                                $shared = '';
                                foreach ((array) ($ctl['options'] ?? []) as $o) {
                                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                                    $ot = is_array($o) ? (string) ($o['title'] ?? ($o['desc'] ?? '')) : '';
                                    $otA = $ot !== '' ? ' title="' . je($ot) . '"' : '';
                                    $selB = ((string) ($data[$nm] ?? '') === $ov) ? ' selected' : '';
                                    $shared .= '<option value="' . je($ov) . '"' . $selB . $otA . '>' . je($ol) . '</option>';
                                }
                                $ctl['options_html'] = $myHtml . $shared;
                            }
                        }
                        /* 📌 助录词条 + 🎤 语音转写：text 字段旁加智能按钮（可点选高频输入 / 语音直接录入或 AI 拆填；只读/统计型不加） */
                        $fieldHtml = FormControls::render($ctl['type'] ?? 'text', $ctl, $v);
                        if (in_array($ctl['type'] ?? '', ['text', 'textarea'], true) && empty($ctl['readonly']) && empty($ONT_RO)) {
                            $fieldHtml = '<div class="ast-wrap">' . $fieldHtml
                                . SmartEntry::renderFieldBtn($nm, (string) ($ctl['label'] ?? $nm))
                                . '<button type="button" class="ast-btn" title="助录词条" onclick="event.preventDefault();astOpen(this)">📌</button></div>';
                        }
                        /* ➕ 枚举申请：select 字段旁加申请按钮（枚举是通用选项，管理员确认后生效）
                           🔖 我的选项：个人私有立即生效（千人千面 · 老路 2026-08-18：员工可定义自己的默认选项） */
                        if (($ctl['type'] ?? '') === 'select' && empty($ctl['readonly']) && empty($ONT_RO)) {
                            $fieldHtml = '<div class="ast-wrap">' . $fieldHtml
                                . '<button type="button" class="ast-btn" title="申请添加枚举项" onclick="event.preventDefault();enumAsk(this)">📌</button>'
                                . '<button type="button" class="ast-btn" title="我的选项（个人私有立即生效）" onclick="event.preventDefault();enumMyOpen(this)">⭐</button></div>';
                        }
                        $cells .= '<div class="f-ctl-cell ' . $wCls . $hCls . '">' . $fieldHtml . $syncTip . '</div>';
                    }
                    if ($cells === '') { continue; }
                    $groups .= '<fieldset class="mg-group"><legend>' . je((string) $gTitle) . '</legend><div class="f-grid">' . $cells . '</div></fieldset>';
                }
                $panels .= '<div class="mt-panel' . ($i === 0 ? ' active' : '') . '" data-panel="' . je($key) . '">' . $groups . '</div>';
            }
            $out .= '<div class="mt-tabs">' . $tabsHtml . '</div><div class="mt-panels">' . $panels . '</div>';
        }

        /* ⑤ 操作栏 */
        /* 🔒 B-3 M1-b（填无漏 2026-09-16）：无审批人告警落在操作栏上方 —— master 是【现行主流】渲染路径；
           实测原 legacy 位（form.php 的 .biz-foot）在 master 模式下整块不输出 ⇒ 告警永不显示（「admin 盲」真根因）。
           口径：HTML 由 form.php 生成（单一事实源），此处只落位。
           判据：master 表单在 pending + 空审批人节点时出现 .flow-warn-noassignee。 */
        if ($flowWarn !== '') { $out .= '<div class="mb-flow-warn">' . $flowWarn . '</div>'; }
        $out .= '<div class="mb-bar">';
        if ($editRec) { $out .= '<a class="btn gray" href="/form.php?f=' . je($code) . '">取消编辑</a>'; }
        if (!$ONT_RO) {
            $out .= '<button class="btn btn-p" type="submit">' . je((string) ($form['submit_label'] ?: '保存')) . '</button>';
            if ($flowId > 0) {
                $out .= '<button type="button" class="btn" style="background:var(--p-info);color:var(--p-card);border:none" onclick="var f=this.closest(\'form\');f.submit_flow.value=1;f.requestSubmit?f.requestSubmit():f.submit()">提交审批</button>'
                    . '<input type="hidden" name="submit_flow" value="">';
            }
            $out .= '<span style="font-size:11.5px;color:var(--p-sub)">编码规则：' . je((string) ($form['code_format'] ?? '') !== '' ? '自动生成（前缀-日期-流水）' : '') . ' · 数据版本留痕 · 审批后生效</span>';
        } else {
            $out .= '<span style="font-size:11.5px;color:var(--p-danger);background:var(--p-danger-bg);border:1px solid #F3D6D0;border-radius:8px;padding:7px 14px">🔒 只读视图</span>';
        }
        $out .= '</div>';

        /* 页面脚本：页签切换 + 分类级联（数据源 /api/category?type=） */
        $out .= <<<JS
<script>
(function(){
  var tabs=document.querySelectorAll('.mt-tab');
  tabs.forEach(function(t){ t.addEventListener('click',function(){
    tabs.forEach(function(x){x.classList.remove('on');});
    t.classList.add('on');
    document.querySelectorAll('.mt-panel').forEach(function(p){p.classList.toggle('active',p.getAttribute('data-panel')===t.getAttribute('data-tab'));});
  });});
  /* ═══ ⛓️ 分类引用：动态级联（不限层数，选父级自动出子级，可挂到最底层）+ 🖼️ 分类画像 ═══
       数据源 /api/category?type=ont 一次拉全量（含特征字段+实例）；路径存 cat_path（JSON），兼容旧 lv1/lv2/lv3 */
  var bar=document.querySelector('.mc-bar');
  if(bar){
    var ont=bar.getAttribute('data-ont')||'mat';
    var prefix=bar.getAttribute('data-prefix')||'cat_lv';
    var startCode=bar.getAttribute('data-start')||'';
    var chain=document.getElementById('mc_chain');
    var pathBox=document.getElementById('mc_path');
    var CATS=null, byP={}, tops=[], catMap={};
    function escC(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
    function catInfo(code){ return catMap[code]||null; }
    function childrenOf(code){ return byP[code||'']||[]; }
    /* 起始层级：startCode 指定 → 第一级直接出该节点的子级（老路 2026-08-18：采购申请直接出采购/请购类，不先选业务单据根） */
    function startLevel(){
      if(!startCode||!catMap[startCode]) return 'tops';
      return startCode;
    }
    function loadCats(){
      return fetch('/api/category?type='+ont).then(function(r){return r.json();}).then(function(d){
        CATS=d.categories||[]; byP={}; tops=[]; catMap={};
        CATS.forEach(function(c){ (byP[c.parent||'']=byP[c.parent||'']||[]).push(c); if(!c.parent) tops.push(c); catMap[c.code]=c; });
      });
    }
    function makeLev(lv){
      var wrap=document.createElement('div'); wrap.className='mc-lev'; wrap.dataset.lv=lv;
      if(chain.children.length){ var ar=document.createElement('span'); ar.className='mc-arrow'; ar.textContent='›'; wrap.appendChild(ar); }
      var sel=document.createElement('select'); sel.className='mc-lv'; sel.id='mc_lv'+lv; sel.name=prefix+lv;
      var info=document.createElement('button'); info.type='button'; info.className='mc-info'; info.title='查看分类画像'; info.textContent='ℹ️';
      wrap.appendChild(sel); wrap.appendChild(info);
      chain.appendChild(wrap);
      return {wrap:wrap, sel:sel, info:info};
    }
    function fillSel(sel, list, cur, ph){
      sel.innerHTML='';
      var o0=document.createElement('option'); o0.value=''; o0.textContent=ph||'— 请选择 —'; sel.appendChild(o0);
      list.forEach(function(c){ var o=document.createElement('option'); o.value=c.code; o.textContent=c.name+(c.desc?'（'+c.desc+'）':''); if(c.code===cur) o.selected=true; sel.appendChild(o); });
      sel.classList.toggle('leaf', !list.length && cur!=='');
    }
    /* 按已选路径重建整条链（编辑回显/兼容旧数据）；startCode 时第一级 = start 的子级 */
    function buildChain(path){
      chain.innerHTML='';
      var prev='';
      var firstList = startLevel()==='tops' ? tops : childrenOf(startLevel());
      var firstParent = startLevel()==='tops' ? '' : startLevel();
      /* start 模式：预置第一级 = start 分类（选中的是 start 本身，但选项列表 = 其子级，减少一级点击） */
      if(startLevel()!=='tops'){
        var node0=makeLev(1);
        fillSel(node0.sel, firstList, path.length?path[0].code:'', '— 请选择采购/请购类型 —');
        bindLev(node0, 1);
        prev=path.length?path[0].code:'';
        path=path.slice(1);
      }
      path.forEach(function(p,i){
        var node=makeLev(i+(startLevel()!=='tops'?2:1));
        fillSel(node.sel, i===0?(startLevel()==='tops'?tops:childrenOf(firstParent)):childrenOf(prev), p.code, '— 第'+(i+(startLevel()!=='tops'?2:1))+'级 —');
        prev=p.code;
        bindLev(node, i+(startLevel()!=='tops'?2:1));
      });
      var last=path.length?path[path.length-1]:null;
      if(last&&last.code){
        var kids=childrenOf(last.code);
        if(kids.length){
          var tail=makeLev(path.length+(startLevel()!=='tops'?2:1));
          fillSel(tail.sel, kids, '', '— 第'+(path.length+(startLevel()!=='tops'?2:1))+'级 —');
          bindLev(tail, path.length+(startLevel()!=='tops'?2:1));
        } else {
          var tip=document.createElement('span'); tip.className='mc-leaf-tip'; tip.textContent='✓ 已挂到最底层'; chain.appendChild(tip);
        }
      }
      syncPath();
    }
    /* 绑定：选择后截断下级 → 有子分类则追加下一级，无则提示已到最底层 */
    function bindLev(node, lv){
      node.sel.addEventListener('change', function(){
        var v=node.sel.value;
        chain.querySelectorAll('.mc-lev').forEach(function(w){ if(parseInt(w.dataset.lv,10)>lv){ w.remove(); } });
        chain.querySelectorAll('.mc-leaf-tip,.mc-has-sub').forEach(function(e){ e.remove(); });
        if(v===''){ syncPath(); return; }
        var kids=childrenOf(v);
        if(kids.length){
          var next=makeLev(lv+1);
          fillSel(next.sel, kids, '', '— 第'+(lv+1)+'级 —');
          bindLev(next, lv+1);
          var htip=document.createElement('span'); htip.className='mc-has-sub';
          htip.textContent='⬇ 该分类下还有 '+kids.length+' 个子分类，建议挂到最底层';
          htip.title='选择下一级继续细分';
          chain.appendChild(htip);
        } else {
          var tip=document.createElement('span'); tip.className='mc-leaf-tip'; tip.textContent='✓ 已挂到最底层'; chain.appendChild(tip);
        }
        syncPath();
      });
      node.info.addEventListener('click', function(){ showCatInfo(node.sel.value, lv); });
    }
    /* 同步完整路径到隐藏字段（人和 AI 都能读） */
    function syncPath(){
      var path=[];
      chain.querySelectorAll('.mc-lev').forEach(function(w){
        var sel=w.querySelector('select');
        if(sel&&sel.value){
          var c=catInfo(sel.value);
          path.push({lv:parseInt(w.dataset.lv,10), code:sel.value, name:c?c.name:sel.value});
        }
      });
      pathBox.value=JSON.stringify(path);
      /* 🔖 细分类枚举默认值联动（老路 2026-08-18：分类引用的分类定义细分类枚举默认值）
         取最后选中的分类（叶子）→ 查该分类枚举默认值 → 匹配表单 select 注入「🏷 分类默认」 */
      var last=path.length?path[path.length-1]:null;
      applyCatEnumDefaults(last?last.code:'');
    }
    /* 分类枚举默认值注入：命中字段 → 在 select 顶部插「🏷 分类默认」optgroup（未选值才预选） */
    function applyCatEnumDefaults(catCode){
      var prevMark=document.querySelectorAll('optgroup[data-catdef]');
      prevMark.forEach(function(g){ g.remove(); });
      if(!catCode){ return; }
      fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'enum_defaults_get',category:catCode})})
        .then(function(r){return r.json();}).then(function(d){
          var defs=d.defaults||[];
          if(!defs.length){ return; }
          var byField={};
          defs.forEach(function(x){ byField[x.field_name]=x; });
          document.querySelectorAll('select[name]').forEach(function(sel){
            var nm=sel.getAttribute('name');
            var def=byField[nm];
            if(!def||!def.value){ return; }
            /* 已选值则不覆盖；空值才插默认并选中 */
            var g=document.createElement('optgroup');
            g.setAttribute('label','🏷 分类默认'); g.setAttribute('data-catdef','1');
            var o=document.createElement('option'); o.value=def.value; o.textContent=def.label||def.value;
            g.appendChild(o);
            var hit=false;
            for(var i=0;i<sel.options.length;i++){ if(sel.options[i].value===def.value){ hit=true; break; } }
            if(!hit){
              var first=sel.firstChild;
              if(first&&first.tagName==='OPTGROUP'&&first.getAttribute('data-catdef')){ sel.insertBefore(g, first.nextSibling); }
              else { sel.insertBefore(g, sel.firstChild); }
            }
            if(!sel.value){ sel.value=def.value; sel.dispatchEvent(new Event('change',{bubbles:true})); }
          });
        }).catch(function(){});
    }
    /* 🖼️ 分类画像弹窗：名称/路径/描述/特征字段/实例——让 AI 和人全面掌握该主数据的类信息 */
    function showCatInfo(code, lv){
      var c=catInfo(code);
      if(!c){ toast('请先选择该级分类，再看画像'); return; }
      var crumb=[], p=code, guard=0;
      while(p&&catMap[p]&&guard<30){ crumb.unshift(catMap[p].name); p=catMap[p].parent; guard++; }
      var kids=childrenOf(code);
      var featRows='';
      (c.fields||[]).forEach(function(f){
        featRows+='<tr><td>'+escC(f.field_name)+' <span style="color:var(--p-hint);font-size:11px">'+escC(f.field_code||'')+'</span></td>'
          +'<td style="width:86px;white-space:nowrap">'+escC(f.data_type||'text')+'</td>'
          +'<td style="color:var(--p-sub)">'+escC(f.description||'')+'</td></tr>';
      });
      var instHtml='';
      (c.instances||[]).forEach(function(i){ instHtml+='<div class="inst">📌 <b>'+escC(i.inst_code||'')+'</b> '+escC(i.inst_name||'')+'</div>'; });
      var crumbHtml=crumb.map(function(n,i){ return i<crumb.length-1?escC(n):'<b>'+escC(n)+'</b>'; }).join(' › ');
      var dlg=document.createElement('div'); dlg.className='mc-dlg on';
      dlg.innerHTML='<div class="db">'
        +'<div class="dt">🖼️ 分类画像 <button class="dx" onclick="this.closest(\'.mc-dlg\').remove()">✕</button></div>'
        +'<div class="dcode">'+escC(c.code||'')+' · 第'+lv+'级'+(kids.length?' · 含 '+kids.length+' 个子分类':' · 最底层（叶子）')+'</div>'
        +'<div class="crumb">路径：'+(crumbHtml||'（顶层）')+'</div>'
        +(c.desc?'<div class="desc">'+escC(c.desc)+'</div>':'')
        +'<div class="sec">🧩 分类特征字段'+(c.fields&&c.fields.length?'（'+c.fields.length+'）':'')+'</div>'
        +(featRows?'<table><tr><th>字段</th><th>类型</th><th>说明</th></tr>'+featRows+'</table>':'<div class="empty">该分类未定义特征字段</div>')
        +'<div class="sec">📎 分类实例'+(c.instances&&c.instances.length?'（'+c.instances.length+'）':'')+'</div>'
        +(instHtml||'<div class="empty">暂无实例</div>')
        +(kids.length?'<div class="ai-tip">💡 该分类下还有 '+kids.length+' 个子分类。主数据尽可能挂到最底层——分类越细，AI 和人对它的认知越准确。</div>'
          :'<div class="ai-tip">🧠 已到最底层分类。AI 将结合本分类的特征字段（用途/标准/风险等）理解这条主数据，选择后自动挂接。</div>')
        +(kids.length?'':'<div class="sec">🔧 细分类枚举默认值 <span style="font-size:11px;color:var(--p-sub)">（老路 2026-08-18：引用本分类时表单枚举自动带出 · 组织级配置）</span></div>'
          +'<div id="ced_box" class="empty">加载中…</div>'
          +'<div id="ced_add" style="margin-top:8px;display:'+(CAT_DEF_CAN?'flex':'none')+';gap:6px;align-items:center">'
          +'<input id="ced_field" placeholder="表单字段名（如 purchaserequisitiontype）" style="flex:1;min-width:0;padding:6px 9px;border:1px solid var(--p-line);border-radius:8px;font-size:12px;box-sizing:border-box">'
          +'<input id="ced_value" placeholder="默认值（如 标准采购）" style="flex:1;min-width:0;padding:6px 9px;border:1px solid var(--p-line);border-radius:8px;font-size:12px;box-sizing:border-box">'
          +'<button type="button" class="btn btn-p" onclick="cedAdd(\''+escC(code)+'\')">＋ 加默认</button></div>'
          +'<div id="ced_noperm" style="margin-top:6px;font-size:11px;color:var(--p-sub);display:'+(CAT_DEF_CAN?'none':'block')+'">📌 分类枚举默认值为<b>组织级配置</b>（影响所有人表单），仅管理员可改。个人习惯用🔖我的选项（只对你生效）；想建议全局用➕发起共享申请（管理员审批后生效）。</div>'
          +'<div id="ced_msg" style="font-size:11.5px;color:var(--p-ok);margin-top:6px"></div>')
        +'</div>';
      document.body.appendChild(dlg);
      /* 加载本分类枚举默认值 */
      if(!kids.length){ cedLoad(code, dlg); }
    }
    /* 🔧 细分类枚举默认值：加载/添加/删除（管理员可配，引用该分类的表单自动带出） */
    function cedLoad(code, dlg){
      var box=dlg.querySelector('#ced_box');
      fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'enum_defaults_get',category:code})})
        .then(function(r){return r.json();}).then(function(d){
          var defs=d.defaults||[];
          if(!defs.length){ box.innerHTML='<div class="empty" style="padding:8px">未配置——引用本分类时表单枚举用共享默认（个人可在🔖里加自己的）</div>'; return; }
          box.innerHTML=defs.map(function(x){
            return '<div style="display:flex;align-items:center;gap:8px;padding:5px 8px;border:1px solid var(--p-line);border-radius:8px;margin-bottom:4px;font-size:12px">'
              +'<b style="flex:1">'+escC(x.field_name)+'</b><span style="color:var(--p-info)">→ '+escC(x.label||x.value)+'</span>'
              +(CAT_DEF_CAN?'<button type="button" class="btn" title="删除该默认" onclick="cedDel(\''+escC(code)+'\',\''+escC(x.field_name)+'\',this)">✕</button>':'')
              +'</div>';
          }).join('');
        }).catch(function(){ box.innerHTML='<div class="empty">加载失败</div>'; });
    }
    function cedAdd(code){
      var f=document.getElementById('ced_field').value.trim();
      var v=document.getElementById('ced_value').value.trim();
      if(!f||!v){ toast('字段名与默认值必填'); return; }
      fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'enum_defaults_get',category:code})})
        .then(function(r){return r.json();}).then(function(d){
          var defs=d.defaults||[];
          var hit=defs.filter(function(x){return x.field_name===f;})[0];
          var list=defs.filter(function(x){return x.field_name!==f;});
          list.push({field:f,value:v,label:v});
          return fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},
            body:JSON.stringify({action:'enum_defaults_save',category:code,defaults:list})});
        }).then(function(r){return r.json();}).then(function(d){
          if(d.ok){ document.getElementById('ced_msg').textContent='✅ 已保存（'+d.count+' 条）；引用本分类时自动带出'; cedLoad(code, document.querySelector('.mc-dlg.on')); }
          else toast(d.error||'保存失败');
        }).catch(function(){ toast('网络错误'); });
    }
    function cedDel(code, field, btn){
      if(!confirm('删除「'+field+'」的默认值？')) return;
      /* 原子单行删除（小八核验 2026-08-18：避免两段式并发丢行） */
      fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'enum_defaults_del',category:code,field:field})})
        .then(function(r){return r.json();}).then(function(d){
          if(d.ok){ toast('已删除'); var dlg=btn.closest('.mc-dlg'); cedLoad(code, dlg); }
          else { toast(d.error||'删除失败（无权限或网络问题）'); }
        }).catch(function(){ toast('网络错误'); });
    }
    loadCats().then(function(){
      var init=[];
      try{ init=JSON.parse(bar.getAttribute('data-path')||'[]')||[]; }catch(e){ init=[]; }
      if(!init.length){ init=[{lv:1,code:'',name:''}]; }
      buildChain(init);
    }).catch(function(){ chain.innerHTML='<span style="font-size:11.5px;color:var(--p-danger)">⚠️ 分类树加载失败</span>'; });
  }
  /* ═══ 🧮 子表行操作：添加/删除/索引/汇总（修复 2026-08-18：master 模式缺 delRow 等 → 子表无法删除） ═══ */
  function stSumAll(tbody){
    var sub = tbody.closest('.subcard');
    if(!sub) return;
    var sumFields = (sub.getAttribute('data-sums')||'').split(',').filter(Boolean);
    sumFields.forEach(function(f){
      var total = 0;
      tbody.querySelectorAll('.st-row').forEach(function(tr){
        var el = tr.querySelector('.st-calc[data-calc="'+f+'"]');
        if(el && el.textContent!==''){ total += parseFloat(el.textContent)||0; }
        else { var inp = tr.querySelector('input[data-f="'+f+'"]'); if(inp){ total += parseFloat(inp.value)||0; } }
      });
      sub.querySelectorAll('.st-sum[data-sum="'+f+'"]').forEach(function(sumEl){ sumEl.textContent = Math.round(total*100)/100; });
    });
  }
  function stReindex(tbody){
    var subKey = tbody.getAttribute('data-sub');
    tbody.querySelectorAll('.st-row').forEach(function(tr, i){
      tr.querySelector('.st-no').textContent = i+1;
      tr.querySelectorAll('input[data-f],select[data-f]').forEach(function(inp){
        inp.name = '_subs['+subKey+']['+i+']['+inp.getAttribute('data-f')+']';
      });
    });
  }
  function stPageRefresh(tbody){
    var sub = tbody.closest('.subcard');
    if(!sub) return;
    var size = parseInt(sub.getAttribute('data-pg-size')||'0',10);
    if(size<=0){ return; }
    var cur = parseInt(sub.getAttribute('data-pg-cur')||'1',10);
    if(window.stPageGo){ window.stPageGo(sub, cur); }
  }
  function addRow(btn){
    var tbody = btn.closest('table').querySelector('.st-body');
    if(!tbody) return;
    var sub = tbody.closest('.subcard');
    var maxRows = parseInt(sub ? sub.getAttribute('data-max-rows')||'0' : '0',10);
    if(maxRows > 0 && tbody.querySelectorAll('.st-row').length >= maxRows){
      toast('已达行数上限 '+maxRows+' 行，请分批/合并（防卡顿）'); return;
    }
    var proto=tbody.querySelector('.st-row');
    if(!proto){ var r=document.createElement('tr'); tbody.appendChild(r); return; }
    var clone=proto.cloneNode(true);
    clone.querySelectorAll('input[data-f],select[data-f]').forEach(function(i){ i.value=''; i.removeAttribute('required'); });
    clone.querySelectorAll('.st-calc').forEach(function(s){ s.textContent=''; });
    tbody.appendChild(clone);
    stReindex(tbody); stSumAll(tbody); stPageRefresh(tbody);
    var first=clone.querySelector('input[data-f]'); if(first) first.focus();
  }
  function delRow(btn){
    var tbody = btn.closest('.st-body');
    if(tbody.querySelectorAll('.st-row').length<=1){ toast('至少保留一行'); return; }
    btn.closest('.st-row').remove();
    stReindex(tbody); stSumAll(tbody); stPageRefresh(tbody);
  }
  window.addRow=addRow; window.delRow=delRow;

  /* ═══ 🎤 智能录入：能听能扫能拍（老路 2026-08-14 铁律） ═══ */
  var FORM_CODE='__FORM_CODE__';
  var REC_ID=__REC_ID__;
  /* 🔧 分类枚举默认值=组织级配置（老路 2026-08-18 补充：用户级习惯不能影响全局；全局定义须管理员/域管理员）
     admin 或域管理员可配；普通用户只读（可发起共享枚举申请 ➕ 走审批） */
  var CAT_DEF_CAN=__CAT_DEF_CAN__;

  /* 语音：Web Speech API，识别后填入当前聚焦字段（能点点选选就不手录 → 能听就不手录） */
  function smartVoice(btn){
    if(!('webkitSpeechRecognition' in window||'SpeechRecognition' in window)){ toast('当前浏览器不支持语音识别，建议用 Edge/Chrome'); return; }
    var SR=window.SpeechRecognition||window.webkitSpeechRecognition;
    var rec=new SR(); rec.lang='zh-CN'; rec.interimResults=false; rec.maxAlternatives=1;
    var active=document.activeElement;
    var target=active&&(active.tagName==='INPUT'||active.tagName==='TEXTAREA')?active:null;
    if(!target){ toast('请先点击要填写的字段，再点语音录入'); return; }
    rec.onresult=function(e){ target.value=e.results[0][0].transcript; target.dispatchEvent(new Event('input',{bubbles:true})); };
    rec.onerror=function(e){ toast('语音识别失败：'+e.error); };
    rec.onend=function(){ btn.disabled=false; btn.textContent='🎤 语音录入'; };
    btn.disabled=true; btn.textContent='🔴 正在听…'; rec.start();
  }
  /* 拍照：选图预览 → AI 识别回填（能拍就不手录） */
  function smartSnap(){
    var inp=document.getElementById('snap_in'); inp.onchange=function(){
      var f=inp.files[0]; if(!f) return;
      var rd=new FileReader(); rd.onload=function(){
        document.getElementById('snap_preview').src=rd.result;
        document.getElementById('snap_ans').textContent='点击「识别」，AI 从图片提取原料信息';
        document.getElementById('snap_dlg').classList.add('on');
      }; rd.readAsDataURL(f); inp.value='';
    }; inp.click();
  }
  function snapRecognize(){
    var img=document.getElementById('snap_preview').src;
    var ask=document.getElementById('snap_ask').value||'请识别这张图片中的原料信息';
    var box=document.getElementById('snap_ans'); box.textContent='🤖 识别中（约 10-30 秒）…';
    fetch('/api/master/vision',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({image:img,form_code:FORM_CODE,question:ask})})
      .then(function(r){return r.json();}).then(function(d){
        if(!d.ok){ box.textContent='识别失败：'+(d.error||'未知'); return; }
        var txt=d.content||'';
        if(d.fields){ /* 结构化回填：逐字段匹配表单控件 */
          var hits=0;
          Object.keys(d.fields).forEach(function(k){
            var v=String(d.fields[k]||'').trim(); if(!v) return;
            var el=document.querySelector('[name="'+k+'"], input[name="'+k+'"]');
            if(el){ el.value=v; el.dispatchEvent(new Event('input',{bubbles:true})); hits++; }
          });
          box.textContent='✅ 已回填 '+hits+' 个字段：'+(Object.keys(d.fields).join('、')||txt.slice(0,80));
        } else { box.textContent=txt; }
      }).catch(function(e){ box.textContent='网络错误：'+e.message; });
  }
  /* 扫码：BarcodeDetector 定位列表记录（能扫就不手输） */
  function smartScan(){
    if(!('BarcodeDetector' in window)){ toast('当前浏览器不支持扫码，建议用 Edge/Chrome'); return; }
    if(!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia){ toast('无摄像头权限'); return; }
    var dlg=document.createElement('div'); dlg.className='ms-dlg on';
    dlg.innerHTML='<div class="d-box"><div class="d-t">📷 扫码定位 <button class="d-x" onclick="this.closest(\'.ms-dlg\').remove()">✕</button></div>'
      +'<video id="scan_v" style="width:100%;max-height:280px;background:#111;border-radius:8px" autoplay playsinline></video>'
      +'<div class="d-ans" style="margin-top:8px">对准条码，自动识别后跳转记录…</div></div>';
    document.body.appendChild(dlg);
    navigator.mediaDevices.getUserMedia({video:{facingMode:'environment'}}).then(function(stream){
      var v=dlg.querySelector('#scan_v'); v.srcObject=stream;
      var det=new BarcodeDetector({formats:['qr_code','ean_13','ean_8','code_128','code_39','upc_a','upc_e','data_matrix']});
      var timer=setInterval(function(){
        det.detect(v).then(function(codes){
          if(codes&&codes.length){
            var val=codes[0].rawValue;
            stream.getTracks().forEach(function(t){t.stop();});
            clearInterval(timer); dlg.remove();
            location.href='/form.php?f='+FORM_CODE+'&q='+encodeURIComponent(val);
          }
        }).catch(function(){});
      },600);
    }).catch(function(e){ dlg.remove(); toast('摄像头开启失败：'+e.message); });
  }
  /* AI 解读：当前记录字段摘要 → 网关问答（AI 同权限、只读） */
  function openAiDlg(){ if(REC_ID<=0){ toast('请先保存该记录后再解读'); return; }
    document.getElementById('ai_dlg').classList.add('on'); document.getElementById('ai_q').focus(); }
  function aiAsk(){
    var q=document.getElementById('ai_q').value.trim(); if(!q){ toast('请输入问题'); return; }
    var box=document.getElementById('ai_ans'); box.textContent='🤖 思考中…';
    fetch('/api/master/ai',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({form_code:FORM_CODE,record_id:REC_ID,question:q})})
      .then(function(r){return r.json();}).then(function(d){
        box.textContent=d.ok?(d.content||'（无回答）'):('失败：'+(d.error||'未知'));
      }).catch(function(e){ box.textContent='网络错误：'+e.message; });
  }
  window.smartVoice=smartVoice; window.smartSnap=smartSnap; window.smartScan=smartScan;
  window.openAiDlg=openAiDlg; window.aiAsk=aiAsk; window.snapRecognize=snapRecognize;

  /* ═══ 📌 助录词条：文本字段高频输入 · 千人千面（老路 2026-08-14） ═══ */
  var astPop=null;
  function astOpen(btn){
    if(astPop){ astPop.remove(); astPop=null; }
    var wrap=btn.closest('.ast-wrap');
    var inp=wrap.querySelector('input,textarea');
    var field=inp?inp.getAttribute('name'):'';
    if(!field){ return; }
    var pop=document.createElement('div'); pop.className='ast-pop on';
    pop.innerHTML='<div class="a-t">📌 助录词条 <b>'+field+'</b></div>'
      +'<div class="ast-list"><div class="ast-empty">加载中…</div></div>'
      +'<div class="ast-add"><input placeholder="输入我的常用词条…"><button type="button">＋ 记入</button></div>';
    wrap.appendChild(pop); astPop=pop;
    var list=pop.querySelector('.ast-list');
    fetch('/api/assist?form_code='+encodeURIComponent(FORM_CODE)+'&field='+encodeURIComponent(field))
      .then(function(r){return r.json();}).then(function(d){
        if(!d.ok||!d.entries.length){ list.innerHTML='<div class="ast-empty">还没有词条——保存过的输入会自动沉淀，也可点「＋ 记入」自定义</div>'; return; }
        list.innerHTML='';
        d.entries.forEach(function(e){
          var it=document.createElement('div'); it.className='ast-item'+(e.use_count>=3?' hot':'');
          it.innerHTML='<span class="t"></span><span class="n">×'+e.use_count+(e.is_custom?'·手':'')+'</span>';
          it.querySelector('.t').textContent=e.term;
          it.addEventListener('click',function(){ inp.value=e.term; inp.dispatchEvent(new Event('input',{bubbles:true})); pop.remove(); astPop=null; });
          list.appendChild(it);
        });
      }).catch(function(){ list.innerHTML='<div class="ast-empty">加载失败</div>'; });
    var addInp=pop.querySelector('.ast-add input');
    var addBtn=pop.querySelector('.ast-add button');
    var doAdd=function(){
      var t=addInp.value.trim(); if(!t){ return; }
      fetch('/api/assist',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({form_code:FORM_CODE,field:field,term:t})})
        .then(function(r){return r.json();}).then(function(d){
          if(d.ok){ inp.value=t; inp.dispatchEvent(new Event('input',{bubbles:true})); pop.remove(); astPop=null; }
          else toast(d.error||'添加失败');
        });
    };
    addBtn.addEventListener('click',function(ev){ ev.preventDefault(); doAdd(); });
    addInp.addEventListener('keydown',function(ev){ if(ev.key==='Enter'){ ev.preventDefault(); doAdd(); } });
    addInp.focus();
  }
  document.addEventListener('click',function(ev){ if(astPop&&!astPop.contains(ev.target)&&!ev.target.classList.contains('ast-btn')){ astPop.remove(); astPop=null; } });
  window.astOpen=astOpen;

  /* ═══ ➕ 枚举申请：通用选项 · 管理员确认（老路 2026-08-14） ═══ */
  function enumAsk(btn){
    var wrap=btn.closest('.ast-wrap');
    var sel=wrap.querySelector('select');
    var field=sel?sel.getAttribute('name'):'';
    if(!field){ return; }
    var dlg=document.createElement('div'); dlg.className='ms-dlg on';
    dlg.innerHTML='<div class="d-box" style="width:min(520px,92vw)">'
      +'<div class="d-t">➕ 申请添加枚举项 <button class="d-x" onclick="this.closest(\'.ms-dlg\').remove()">✕</button></div>'
      +'<div style="font-size:12px;color:var(--p-sub);margin-bottom:10px">字段：<b style="color:var(--p-info)">'+field+'</b> ｜ 枚举是通用选项（所有人可见），提交后需管理员确认生效<br>四项定义：<b>字段值</b>（存库）/ <b>名称</b>（显示）/ <b>说明</b>（语义）/ <b>排序号</b>（位置）——人和 AI 都理解</div>'
      +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px">'
      +'<div><label style="font-size:11px;color:var(--p-sub)">字段值 *</label><input id="ep_value" placeholder="如 kg（存库用）" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px"></div>'
      +'<div><label style="font-size:11px;color:var(--p-sub)">名称 *</label><input id="ep_term" placeholder="如 千克（显示用）" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px"></div>'
      +'<div><label style="font-size:11px;color:var(--p-sub)">说明</label><input id="ep_desc" placeholder="如 千克是质量单位（AI 理解语义）" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px"></div>'
      +'<div><label style="font-size:11px;color:var(--p-sub)">排序号（0=末尾）</label><input id="ep_sort" type="number" value="0" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px"></div>'
      +'</div>'
      +'<div style="margin-bottom:12px"><textarea id="ep_reason" rows="2" placeholder="申请理由（可选）" style="width:100%;box-sizing:border-box;padding:8px 12px;border:1px solid var(--p-line);border-radius:8px;font-size:12px"></textarea></div>'
      +'<div style="display:flex;justify-content:flex-end;gap:8px"><button type="button" class="btn gray" onclick="this.closest(\'.ms-dlg\').remove()">取消</button>'
      +'<button type="button" class="btn btn-p" id="ep_submit" onclick="enumSubmit(\''+field+'\',this)">提交申请</button></div>'
      +'<div id="ep_msg" style="font-size:12px;color:var(--p-ok);margin-top:8px"></div>'
      +'</div>';
    document.body.appendChild(dlg);
    document.getElementById('ep_term').addEventListener('input',function(){
      var v=document.getElementById('ep_value'); if(!v.value){ v.value=this.value; }
    });
  }
  function enumSubmit(field,btn){
    var dlg=btn.closest('.ms-dlg');
    var term=document.getElementById('ep_term').value.trim();
    var value=document.getElementById('ep_value').value.trim()||term;
    var desc=document.getElementById('ep_desc').value.trim();
    var sort=parseInt(document.getElementById('ep_sort').value,10)||0;
    var reason=document.getElementById('ep_reason').value.trim();
    if(!term){ toast('请输入名称'); return; }
    btn.disabled=true; btn.textContent='提交中…';
    fetch('/api/enum-proposal',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({master_code:FORM_CODE,field:field,proposal:term,value:value,desc:desc,sort:sort,reason:reason})})
      .then(function(r){return r.json();}).then(function(d){
        if(d.ok){ document.getElementById('ep_msg').textContent='✅ '+d.tip; btn.remove();
          setTimeout(function(){ dlg.remove(); },1600); }
        else { btn.disabled=false; btn.textContent='提交申请'; toast(d.error||'提交失败'); }
      }).catch(function(e){ btn.disabled=false; btn.textContent='提交申请'; toast('网络错误：'+e.message); });
  }
  window.enumAsk=enumAsk; window.enumSubmit=enumSubmit;

  /* ═══ 🔖 我的选项：个人私有默认枚举 · 立即生效（千人千面 · 老路 2026-08-18）═══ */
  function enumMyOpen(btn){
    var wrap=btn.closest('.ast-wrap');
    var sel=wrap.querySelector('select');
    var field=sel?sel.getAttribute('name'):'';
    if(!field){ return; }
    var dlg=document.createElement('div'); dlg.className='ms-dlg on';
    dlg.innerHTML='<div class="d-box" style="width:min(520px,92vw)">'
      +'<div class="d-t">🔖 我的选项（个人默认 · 立即生效） <button class="d-x" onclick="this.closest(\'.ms-dlg\').remove()">✕</button></div>'
      +'<div style="font-size:12px;color:var(--p-sub);margin-bottom:10px">字段：<b style="color:var(--p-info)">'+field+'</b> ｜ 只对你可见，添加即生效；选过的选项自动记频上浮<br>想申请让<b>所有人</b>可用？用旁边的 ➕ 申请添加枚举项（管理员确认后生效）</div>'
      +'<div id="em_list" style="margin-bottom:10px"><div style="color:var(--p-sub);font-size:12px">加载中…</div></div>'
      +'<div style="display:flex;gap:8px"><input id="em_val" placeholder="我的选项（如 整件采购）" style="flex:1;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px">'
      +'<button type="button" class="btn btn-p" onclick="enumMyAdd(\''+field+'\',this)">＋ 添加</button></div>'
      +'<div id="em_msg" style="font-size:12px;color:var(--p-ok);margin-top:8px"></div>'
      +'</div>';
    document.body.appendChild(dlg);
    var inp=document.getElementById('em_val');
    inp.addEventListener('keydown',function(ev){ if(ev.key==='Enter'){ ev.preventDefault(); enumMyAdd(field,dlg.querySelector('.btn-p')); } });
    inp.focus();
    loadMyList(field, dlg);
  }
  function loadMyList(field, dlg){
    var box=dlg.querySelector('#em_list');
    fetch('/api/enum-personal?master_code='+encodeURIComponent(FORM_CODE)+'&field='+encodeURIComponent(field))
      .then(function(r){return r.json();}).then(function(d){
        var es=d.entries||[];
        if(!es.length){ box.innerHTML='<div style="color:var(--p-sub);font-size:12px;padding:6px 2px">还没有我的选项——添加后下拉顶部立即出现（也可在下面输入框直接添加）</div>'; return; }
        box.innerHTML=es.map(function(e){
          return '<div style="display:flex;align-items:center;gap:8px;padding:6px 8px;border:1px solid var(--p-line);border-radius:8px;margin-bottom:5px;font-size:12.5px">'
            +'<button type="button" class="btn" style="flex:1;text-align:left" onclick="enumMyPick(\''+field+'\',\''+e.value.replace(/'/g,"\\'")+'\',\''+e.label.replace(/'/g,"\\'")+'\')">'+e.label+' <span style="color:var(--p-sub);font-size:11px">（用 '+e.use_count+' 次）</span></button>'
            +'<button type="button" class="btn" title="删除我的选项" onclick="enumMyDel('+e.id+',\''+field+'\',this)">✕</button></div>';
        }).join('');
      }).catch(function(){ box.innerHTML='<div style="color:var(--p-sub)">加载失败</div>'; });
  }
  function enumMyPick(field,value,label){
    /* 填入下拉并选中 */
    var wrap=document.querySelector('.ast-wrap select[name="'+field+'"]');
    if(!wrap){ return; }
    var hit=false;
    for(var i=0;i<wrap.options.length;i++){ if(wrap.options[i].value===value){ wrap.selectedIndex=i; hit=true; break; } }
    if(!hit){
      var o=document.createElement('option'); o.value=value; o.textContent=label||value; wrap.appendChild(o); wrap.selectedIndex=wrap.options.length-1;
    }
    wrap.dispatchEvent(new Event('change',{bubbles:true}));
    toast('✅ 已填入「'+label+'」');
  }
  function enumMyAdd(field,btn){
    var val=document.getElementById('em_val').value.trim();
    if(!val){ toast('请输入选项内容'); return; }
    btn.disabled=true; btn.textContent='添加中…';
    fetch('/api/enum-personal',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({master_code:FORM_CODE,field:field,value:val,label:val})})
      .then(function(r){return r.json();}).then(function(d){
        btn.disabled=false; btn.textContent='＋ 添加';
        if(d.ok){ document.getElementById('em_val').value=''; document.getElementById('em_msg').textContent='✅ '+d.tip;
          var dlg=btn.closest('.ms-dlg'); loadMyList(field, dlg); enumMyPick(field,val,val); }
        else toast(d.error||'添加失败');
      }).catch(function(){ btn.disabled=false; btn.textContent='＋ 添加'; toast('网络错误'); });
  }
  function enumMyDel(id,field,btn){
    if(!confirm('删除该我的选项？')) return;
    fetch('/api/enum-personal/remove',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
      .then(function(r){return r.json();}).then(function(d){
        if(d.ok){ var dlg=btn.closest('.ms-dlg'); loadMyList(field, dlg); }
      }).catch(function(){ toast('网络错误'); });
  }
  /* 选中自动记频：select 变更 → touch（高频上浮） */
  document.addEventListener('change',function(ev){
    var el=ev.target;
    if(el&&el.tagName==='SELECT'&&el.name){
      var v=el.value;
      if(v===''||v===null) return;
      if(!el.closest('.ast-wrap')) return; /* 只记带智能按钮的枚举字段 */
      fetch('/api/enum-personal/touch',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({master_code:FORM_CODE,field:el.name,value:v})}).catch(function(){});
    }
  });
  window.enumMyOpen=enumMyOpen; window.enumMyPick=enumMyPick; window.enumMyAdd=enumMyAdd; window.enumMyDel=enumMyDel;
})();
</script>
JS;
        $out .= VoiceAssistant::renderFloater();
        $out .= '<script>' . SmartEntry::js() . '</script>';
        $out .= '<script>' . VoiceAssistant::js() . '</script>';
        $out = str_replace('__FORM_CODE__', je((string) ($ctx['code'] ?? '')), $out);
        $out = str_replace('__REC_ID__', (string) $recordId, $out);
        /* 🔧 分类枚举默认值=组织级配置：admin 或域管理员可配（老路 2026-08-18 补充） */
        $catDefCan = 'false';
        $meU = $_SESSION['portal_user'] ?? null;
        if ($meU) {
            $myRolesU = (array) ($meU['roles'] ?? [$meU['role'] ?? '']);
            if (in_array('admin', $myRolesU, true)) { $catDefCan = 'true'; }
            else {
                /* 域管理员：按表单引用分类的 resource_domain 判断（简化：表单所属域） */
                $domAdmin = ['TY' => 'ty_admin','RD' => 'rd_admin','SD' => 'sd_admin','PO' => 'po_admin','MM' => 'mm_admin','PP' => 'pp_admin','QM' => 'qm_admin','FC' => 'fc_admin'];
                $fmDom = (string) ($form['domain'] ?? '');
                if ($fmDom !== '' && isset($domAdmin[$fmDom]) && in_array($domAdmin[$fmDom], $myRolesU, true)) { $catDefCan = 'true'; }
            }
        }
        $out = str_replace('__CAT_DEF_CAN__', $catDefCan, $out);
        return $out;
    }
}
}
