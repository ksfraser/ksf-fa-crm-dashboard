<?php
declare(strict_types=1);
namespace Ksfraser\FrontAccounting\CRM\Dashboard\Service;
use Ksfraser\FrontAccounting\CRM\Dashboard\DTO\DashboardDTO;
use Ksfraser\FrontAccounting\CRM\Dashboard\Repository\DashboardRepository;
use ksfraser\RelatedTo\DTO\RelatedRecordDto;
final class DashboardService {
    private $repo;
    public function __construct(?DashboardRepository $repo = null) { $this->repo = $repo ?? new DashboardRepository(); }
    public function resolveById(int $id, ?RelatedRecordDto $dto = null): array {
        $row = $this->repo->findById($id);
        if ($row === null) {
            return array('dto' => new RelatedRecordDto('ksf_crm_dashboard_widget', '0', 'ksf_crm_dashboard_widget', '0', null), 'fields' => $this->fieldMap(), 'labels' => $this->labelMap(), 'url' => '#', 'label' => _('Dashboard Widget #') . (string) $id);
        }
        $r = DashboardDTO::fromArray($row);
        $dto = $dto ?? new RelatedRecordDto('ksf_crm_dashboard_widget', (string) $r->widget_id, 'ksf_crm_dashboard_widget', (string) $r->widget_id, null);
        return array(
            'dto' => $dto,
            'fields' => array(
                'widget_id' => (string) $r->widget_id,
                'name' => $r->name,
                'type' => $r->type,
                'position' => $r->position,
                'is_active' => $r->is_active,
            ),
            'labels' => $this->labelMap(),
            'url' => '/modules/ksf_FA_CRM_Dashboard/pages/dashboard_widget_form.php?action=edit&widget_id=' . $r->widget_id,
            'label' => $r->getDisplayLabel(),
        );
    }
    public function listAll(): array {
        $rows = $this->repo->findAll();
        $results = array();
        foreach ($rows as $row) {
            $r = DashboardDTO::fromArray($row);
            $results[] = array(
                'id' => $r->widget_id,
                'dto' => new RelatedRecordDto('ksf_crm_dashboard_widget', (string) $r->widget_id, 'ksf_crm_dashboard_widget', (string) $r->widget_id, null),
                'fields' => array(
                    'widget_id' => (string) $r->widget_id,
                    'name' => $r->name,
                    'type' => $r->type,
                    'position' => $r->position,
                    'is_active' => $r->is_active,
                ),
                'labels' => $this->labelMap(),
                'url' => '/modules/ksf_FA_CRM_Dashboard/pages/dashboard_widget_form.php?action=edit&widget_id=' . $r->widget_id,
                'label' => $r->getDisplayLabel(),
            );
        }
        return $results;
    }
    public function insertWidget(array $data): int {
        return $this->repo->insertWidget($data);
    }
    public function updateState(int $widgetId, string $isActive, string $name = null): void {
        $this->repo->updateState($widgetId, $isActive, $name);
        dashboard_widget_state_changed((string) $widgetId, '', 'updated', array('is_active' => $isActive));
    }
    public function fieldMap(): array { return $this->labelMap(); }
    public function labelMap(): array {
        return array(
            'widget_id' => _('Widget ID'),
            'name' => _('Widget Name'),
            'type' => _('Widget Type'),
            'position' => _('Position'),
            'is_active' => _('Active'),
        );
    }
    public function getStateTransitions(string $currentState): array {
        return array();
    }
    public function isAllowedTransition(string $fromState, string $toState): bool {
        return false;
    }

    /**
     * Compute CRM KPI dashboard values.
     *
     * @return array<string, mixed>
     */
    public function computeKpis(): array {
        $kpis = array();

        if (function_exists('db_query') && defined('TB_PREF')) {
            // Lead count
            $res = db_query("SELECT COUNT(*) AS c FROM " . TB_PREF . "ksf_crm_leads", 'Cannot count leads');
            $row = db_fetch_assoc($res);
            $kpis['lead_count'] = (int) ($row['c'] ?? 0);

            // Opportunity count by status
            $res = db_query("SELECT status, COUNT(*) AS c FROM " . TB_PREF . "ksf_crm_opportunities GROUP BY status", 'Cannot count opportunities');
            $oppByStatus = array();
            while (($r = db_fetch_assoc($res)) !== false && $r !== null) {
                $oppByStatus[$r['status']] = (int) $r['c'];
            }
            $kpis['opportunities_by_status'] = $oppByStatus;

            // Pipeline value (open opportunities total)
            $res = db_query("SELECT COALESCE(SUM(total), 0) AS total FROM " . TB_PREF . "ksf_crm_opportunities WHERE status <> 'won' AND status <> 'lost'", 'Cannot sum pipeline');
            $row = db_fetch_assoc($res);
            $kpis['pipeline_value'] = (float) ($row['total'] ?? 0);

            // Quote count and conversion
            $res = db_query("SELECT status, COUNT(*) AS c FROM " . TB_PREF . "ksf_crm_quotes GROUP BY status", 'Cannot count quotes');
            $quoteByStatus = array();
            while (($r = db_fetch_assoc($res)) !== false && $r !== null) {
                $quoteByStatus[$r['status']] = (int) $r['c'];
            }
            $kpis['quotes_by_status'] = $quoteByStatus;

            // Conversion rate: won opportunities / total opportunities with outcome
            $res = db_query("SELECT
                SUM(CASE WHEN status = 'won' THEN 1 ELSE 0 END) AS won,
                SUM(CASE WHEN status IN ('won','lost') THEN 1 ELSE 0 END) AS decided
                FROM " . TB_PREF . "ksf_crm_opportunities", 'Cannot compute conversion');
            $row = db_fetch_assoc($res);
            $won = (int) ($row['won'] ?? 0);
            $decided = (int) ($row['decided'] ?? 0);
            $kpis['conversion_rate'] = $decided > 0 ? round(($won / $decided) * 100, 2) : 0;

            // Expiring quotes (valid_until within 7 days, not accepted)
            $res = db_query("SELECT COUNT(*) AS c FROM " . TB_PREF . "ksf_crm_quotes
                WHERE status = 'sent'
                AND valid_until IS NOT NULL
                AND valid_until <> ''
                AND valid_until <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                AND valid_until >= CURDATE()", 'Cannot count expiring quotes');
            $row = db_fetch_assoc($res);
            $kpis['expiring_quotes'] = (int) ($row['c'] ?? 0);

            // Overdue helpdesk cases (SLA breached)
            $res = db_query("SELECT COUNT(*) AS c FROM " . TB_PREF . "ksf_crm_helpdesk_cases
                WHERE sla_breached = 1 AND status <> 'closed'", 'Cannot count breached SLA');
            $row = db_fetch_assoc($res);
            $kpis['sla_breached'] = (int) ($row['c'] ?? 0);

            // Expiring contracts (end_date within 30 days, active)
            $res = db_query("SELECT COUNT(*) AS c FROM " . TB_PREF . "ksf_crm_contracts
                WHERE status = 'active'
                AND end_date IS NOT NULL
                AND end_date <> ''
                AND end_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                AND end_date >= CURDATE()", 'Cannot count expiring contracts');
            $row = db_fetch_assoc($res);
            $kpis['expiring_contracts'] = (int) ($row['c'] ?? 0);
        }

        return $kpis;
    }
}
