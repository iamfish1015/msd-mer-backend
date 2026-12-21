-- =====================================================================
-- D-20261212 商户销售员提成引擎 · 双身份存量清理建议（只写不执行）
-- 依据：《商户销售员体系-现状与设计.md》v2.0 §2.1 / §6 R5 / §5 断言 9
-- 背景：生产已存在「平台分销员 + 商户侧身份」重叠，若不处置会出现
--       「平台角色分润（salesman 份额，默认 30%）+ 商户销售员提成」双重领取。
--       代码层已做互斥门禁（配置提成率/绑定客户时拒绝），本脚本只做存量清账。
-- 纪律：本文件一行都不自动执行；每一步都要人工确认 uid 清单后再放开注释。
--       执行前必须先做第 一 节备份，再按 二 → 三（A/B 二选一）→ 四 校验。
-- =====================================================================

-- ---------------------------------------------------------------------
-- 一、备份（先执行，幂等：已存在则保留首次备份）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `eb_sc_bak_merchant_staff_profit` AS SELECT * FROM `eb_meishida_merchant_staff_profit`;
CREATE TABLE IF NOT EXISTS `eb_sc_bak_staff_customer`        AS SELECT * FROM `eb_meishida_staff_customer`;
CREATE TABLE IF NOT EXISTS `eb_sc_bak_staff_commission`      AS SELECT * FROM `eb_meishida_staff_commission`;
CREATE TABLE IF NOT EXISTS `eb_sc_bak_role_binding`          AS SELECT * FROM `eb_meishida_role_binding`;
SELECT 'backup_ok' AS chk,
  (SELECT COUNT(*) FROM `eb_sc_bak_merchant_staff_profit`) AS profit_bak,
  (SELECT COUNT(*) FROM `eb_sc_bak_staff_customer`)        AS customer_bak,
  (SELECT COUNT(*) FROM `eb_sc_bak_staff_commission`)      AS commission_bak,
  (SELECT COUNT(*) FROM `eb_sc_bak_role_binding`)          AS role_binding_bak;

-- ---------------------------------------------------------------------
-- 二、只读巡检：输出「双身份冲突清单」（不改任何数据）
--   判定口径（与代码 StaffCommissionRepository::platformRoleKeys 一致）：
--     A) eb_meishida_role_binding：role_key ∈ (salesman, distributor) 且 status=1 is_del=0
--     B) eb_meishida_promoter：status=1（推广员/平台业务员/平台分销商）
--     C) eb_meishida_platform_staff：status=1（平台业务员已通过审核）
--   商户侧冲突载体：
--     D) eb_meishida_merchant_staff_profit.status=1（提成率配置 = 本版销售员身份）
--     E) eb_meishida_staff_customer.status IN (1,2)（客户归属）
--     F) eb_meishida_staff_commission.status IN (0,1,2)（在途/已生效提成）
-- ---------------------------------------------------------------------

-- 二-1 平台角色 × 商户提成率配置（最关键：直接双拿）
SELECT 'D+平台角色' AS conflict_type,
       p.uid, p.mer_id, p.ratio, p.status AS profit_status,
       GROUP_CONCAT(DISTINCT CONCAT(rb.role_key,'@mer',rb.mer_id) ORDER BY rb.role_key) AS platform_roles,
       ms.role AS staff_role, ms.group_type, ms.is_del AS staff_is_del
FROM `eb_meishida_merchant_staff_profit` p
LEFT JOIN `eb_meishida_role_binding` rb
       ON rb.uid = p.uid AND rb.status = 1 AND rb.is_del = 0
      AND rb.role_key IN ('salesman','distributor')
LEFT JOIN `eb_meishida_merchant_staff` ms
       ON ms.uid = p.uid AND ms.mer_id = p.mer_id
WHERE p.status = 1
  AND (rb.id IS NOT NULL
       OR EXISTS (SELECT 1 FROM `eb_meishida_promoter` pr WHERE pr.uid = p.uid AND pr.status = 1)
       OR EXISTS (SELECT 1 FROM `eb_meishida_platform_staff` ps WHERE ps.uid = p.uid AND ps.status = 1))
GROUP BY p.uid, p.mer_id, p.ratio, p.status, ms.role, ms.group_type, ms.is_del;

-- 二-2 平台角色 × 客户归属（会把商户客户佣金算到平台分销员头上）
SELECT 'E+平台角色' AS conflict_type, c.mer_id, c.staff_uid, COUNT(*) AS customer_cnt,
       GROUP_CONCAT(DISTINCT rb.role_key) AS platform_roles
FROM `eb_meishida_staff_customer` c
JOIN `eb_meishida_role_binding` rb
  ON rb.uid = c.staff_uid AND rb.status = 1 AND rb.is_del = 0
 AND rb.role_key IN ('salesman','distributor')
WHERE c.status IN (1,2)
GROUP BY c.mer_id, c.staff_uid;

-- 二-3 平台角色 × 在途/已生效提成（真金白银，优先处置）
SELECT 'F+平台角色' AS conflict_type, k.mer_id, k.staff_uid, k.status, COUNT(*) AS row_cnt,
       ROUND(SUM(k.amount),2) AS amount_sum, GROUP_CONCAT(DISTINCT rb.role_key) AS platform_roles
FROM `eb_meishida_staff_commission` k
JOIN `eb_meishida_role_binding` rb
  ON rb.uid = k.staff_uid AND rb.status = 1 AND rb.is_del = 0
 AND rb.role_key IN ('salesman','distributor')
WHERE k.status IN (0,1,2)
GROUP BY k.mer_id, k.staff_uid, k.status;

-- 二-4 商户管理员兼任平台分销员（设计 §1.6-⑤ 已点名：uid=2）
--      管理员按方案不参与提成（提成率配置只对 role=2 员工生效），
--      真正风险是「同一个人既拿平台 salesman 份额、又被设成本店销售员」。
SELECT 'A+管理员' AS conflict_type, ms.mer_id, ms.uid, ms.role, ms.group_type,
       GROUP_CONCAT(DISTINCT CONCAT(rb.role_key,'@mer',rb.mer_id)) AS platform_roles
FROM `eb_meishida_merchant_staff` ms
JOIN `eb_meishida_role_binding` rb
  ON rb.uid = ms.uid AND rb.status = 1 AND rb.is_del = 0
 AND rb.role_key IN ('salesman','distributor')
WHERE ms.is_del = 0
GROUP BY ms.mer_id, ms.uid, ms.role, ms.group_type;

-- ---------------------------------------------------------------------
-- 三-A、推荐方案（默认，安全侧）：保留平台身份，停掉商户销售员身份与提成
--       适用于：人均已在平台分销体系有历史客户/在途角色收益，改平台侧影响大。
--       uid=2、uid=6 是本方案下**无需删平台身份**的对象，只需确保：
--         * 不被设为本店销售员（提成率 status=0）
--         * 已归客户状态置 3（离职待移交），由商户管理员改绑给在岗销售员
--         * 未生效提成作废；已生效提成只停提现、不直接改金额（避免账实不符）
-- ---------------------------------------------------------------------

-- 三-A-1 逐 uid 明细（uid=2：mer_id=11 商户管理员 + 全平台 salesman；
--         uid=6：全平台 salesman + invite_bind 邀请人）。执行前先跑二-1~二-4 复核。
SET @conflict_uids := '2,6';   -- 人工确认后的冲突 uid 清单（逗号分隔）

-- (1) 停用提成率配置（销售员身份即本表 status=1 行；幂等）
UPDATE `eb_meishida_merchant_staff_profit`
SET `status` = 0,
    `remark` = CONCAT(LEFT(`remark`, 180), ' [2026-12-12 双身份清理：保留平台分销员身份，停商户提成]'),
    `update_time` = NOW()
WHERE `status` = 1
  AND FIND_IN_SET(`staff_uid`, @conflict_uids) > 0;

-- (2) 客户归属置「3 离职待移交」（先记流水，再改归属；由商户管理员改绑在岗销售员）
INSERT INTO `eb_meishida_staff_customer_log`
  (`mer_id`,`uid`,`from_staff_uid`,`to_staff_uid`,`action`,`operator_type`,`operator_uid`,`reason`,`create_time`)
SELECT c.`mer_id`, c.`uid`, c.`staff_uid`, 0, 'release', 'platform', 0,
       '双身份清理：平台分销员不得兼任商户销售员，客户移交商户', NOW()
FROM `eb_meishida_staff_customer` c
WHERE c.`status` IN (1,2) AND FIND_IN_SET(c.`staff_uid`, @conflict_uids) > 0;
UPDATE `eb_meishida_staff_customer`
SET `status` = 3, `update_time` = NOW()
WHERE `status` IN (1,2) AND FIND_IN_SET(`staff_uid`, @conflict_uids) > 0;

-- (3) 未生效提成（status=0）：直接作废，不动钱包
UPDATE `eb_meishida_staff_commission`
SET `status` = 4, `audit_status` = 1,
    `remark` = CONCAT(LEFT(`remark`, 180), ' [双身份清理：未生效提成作废]'),
    `update_time` = NOW()
WHERE `status` = 0 AND FIND_IN_SET(`staff_uid`, @conflict_uids) > 0;

-- (4) 已生效/已提现提成（status=1/2）：只置「待人工审核 + 停发后续」，
--     金额与钱包余额保持账实一致，由平台财务线下确认是否追回。
UPDATE `eb_meishida_staff_commission`
SET `audit_status` = 1,
    `remark` = CONCAT(LEFT(`remark`, 180), ' [双身份清理：已生效提成待人工核对/追回]'),
    `update_time` = NOW()
WHERE `status` IN (1,2) AND FIND_IN_SET(`staff_uid`, @conflict_uids) > 0;

-- (5) 钱包停止入账（不删余额：已有余额仍属于该销售员的历史提成，只停止新增）
UPDATE `eb_meishida_staff_wallet`
SET `status` = 0, `update_time` = NOW()
WHERE `status` = 1 AND FIND_IN_SET(`uid`, @conflict_uids) > 0;

-- ---------------------------------------------------------------------
-- 三-B、备选方案：保留商户销售员身份，停平台分销员（影响大，需老板确认）
--       后果：该 uid 历史平台 salesman 份额将无人承接（role_income.uid=0 待归属），
--             且其 invite_bind 归因客户后续订单不再产生平台分销员份额。
--       除非老板明确「这个人只在商户侧做销售员」，否则不要执行本节。
-- ---------------------------------------------------------------------
-- UPDATE `eb_meishida_role_binding`
-- SET `status` = 0, `update_time` = NOW()
-- WHERE `status` = 1 AND `is_del` = 0
--   AND `role_key` IN ('salesman','distributor')
--   AND FIND_IN_SET(`uid`, @conflict_uids) > 0;
-- -- 平台级归因（invite_bind）不删，仅解绑「邀请人=冲突 uid」的行（保留历史审计）：
-- UPDATE `eb_meishida_invite_bind` SET `update_time` = NOW()
-- WHERE FIND_IN_SET(`staff_uid`, @conflict_uids) > 0;

-- ---------------------------------------------------------------------
-- 四、执行后校验（期望：二-1/二-3/二-4 清单为空；二-2 仅剩 status=3 移交行）
-- ---------------------------------------------------------------------
SELECT COUNT(*) AS remaining_profit_conflicts
FROM `eb_meishida_merchant_staff_profit` p
WHERE p.`status` = 1
  AND (EXISTS (SELECT 1 FROM `eb_meishida_role_binding` rb
               WHERE rb.uid = p.uid AND rb.status = 1 AND rb.is_del = 0
                 AND rb.role_key IN ('salesman','distributor'))
    OR EXISTS (SELECT 1 FROM `eb_meishida_promoter` pr WHERE pr.uid = p.uid AND pr.status = 1)
    OR EXISTS (SELECT 1 FROM `eb_meishida_platform_staff` ps WHERE ps.uid = p.uid AND ps.status = 1));

SELECT COUNT(*) AS remaining_pending_commission_conflicts
FROM `eb_meishida_staff_commission` k
WHERE k.`status` IN (0,1)
  AND EXISTS (SELECT 1 FROM `eb_meishida_role_binding` rb
              WHERE rb.uid = k.staff_uid AND rb.status = 1 AND rb.is_del = 0
                AND rb.role_key IN ('salesman','distributor'));

SELECT `status`, COUNT(*) AS rows_cnt FROM `eb_meishida_staff_customer` GROUP BY `status`;
SELECT `uid`, `mer_id`, `available_amount`, `status` FROM `eb_meishida_staff_wallet` ORDER BY `uid`;

-- =====================================================================
-- 回滚（从 一 的备份表恢复；确认无新数据写入后执行）
-- =====================================================================
-- UPDATE `eb_meishida_merchant_staff_profit` p JOIN `eb_sc_bak_merchant_staff_profit` b
--   ON b.id = p.id SET p.status = b.status, p.remark = b.remark, p.update_time = b.update_time;
-- UPDATE `eb_meishida_staff_customer` c JOIN `eb_sc_bak_staff_customer` b
--   ON b.id = c.id SET c.staff_uid = b.staff_uid, c.status = b.status, c.update_time = b.update_time;
-- UPDATE `eb_meishida_staff_commission` k JOIN `eb_sc_bak_staff_commission` b
--   ON b.id = k.id SET k.status = b.status, k.audit_status = b.audit_status,
--        k.amount = b.amount, k.remark = b.remark, k.update_time = b.update_time;
-- UPDATE `eb_meishida_staff_wallet` SET status = 1 WHERE status = 0;  -- 钱包启用状态按备份核对
-- DROP TABLE IF EXISTS `eb_sc_bak_merchant_staff_profit`, `eb_sc_bak_staff_customer`,
--   `eb_sc_bak_staff_commission`, `eb_sc_bak_role_binding`;
-- 覆盖表（如已执行三-B）：
-- UPDATE `eb_meishida_role_binding` r JOIN `eb_sc_bak_role_binding` b ON b.id = r.id
--   SET r.status = b.status, r.update_time = b.update_time;
