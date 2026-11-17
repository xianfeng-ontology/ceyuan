<?php
/* 🏢 OrgService · 场景组织（复合调味品代工）只读 */
require_once __DIR__ . '/Config.php';

class OrgService
{
    public static function tree(): array
    {
        $pdo = Database::pdo();
        $orgs = $pdo->query("SELECT id,code,name,parent_id,org_type FROM orgs WHERE status='active' ORDER BY sort,id")->fetchAll(PDO::FETCH_ASSOC);
        $emps = $pdo->query("SELECT emp_no,name,dept_code,title,level FROM employees WHERE status='active' AND dept_code<>'' ORDER BY emp_no")->fetchAll(PDO::FETCH_ASSOC);
        $byDept = [];
        foreach ($emps as $e) { $byDept[$e['dept_code']][] = $e; }
        foreach ($orgs as &$o) { $o['people'] = $byDept[$o['code']] ?? []; }
        return ['ok' => true, 'orgs' => $orgs, 'note' => '场景杜撰-20261027（复合调味品代工）'];
    }

    public static function people(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT e.emp_no,e.name,e.dept_code,o.name dept_name,e.title,e.level,e.phone,e.email,e.reports_to,u.username
            FROM employees e LEFT JOIN orgs o ON o.code=e.dept_code LEFT JOIN portal_users u ON u.id=e.user_id
            WHERE e.status='active' AND e.dept_code<>'' ORDER BY e.dept_code,e.emp_no")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'people' => $rows, 'count' => count($rows)];
    }

    public static function stats(): array
    {
        $pdo = Database::pdo();
        return ['ok' => true,
            'depts' => (int) $pdo->query("SELECT COUNT(*) FROM orgs WHERE code LIKE 'DEPT-%' AND status='active'")->fetchColumn(),
            'employees' => (int) $pdo->query("SELECT COUNT(*) FROM employees WHERE status='active' AND dept_code<>''")->fetchColumn(),
            'accounts' => (int) $pdo->query("SELECT COUNT(*) FROM portal_users WHERE username IN ('wangxl','zhangw','liujg','chengl','zhoum','ligq')")->fetchColumn(),
            'named_owners' => (int) $pdo->query("SELECT COUNT(*) FROM agent_defs WHERE owner LIKE '%（%'")->fetchColumn(),
            'source' => '场景杜撰-20261027'];
    }
}
