<?php
declare(strict_types=1);

if (!function_exists('hook_invoke_all')) {
    return;
}

function dashboard_widget_state_changed($widgetId, $fromState, $toState, $meta = array()) {
    $data = array(
        'widget_id' => $widgetId,
        'from_state' => $fromState,
        'to_state' => $toState,
        'meta' => $meta,
    );
    hook_invoke_all('DASHBOARD_STATE_CHANGED', $data);
}
