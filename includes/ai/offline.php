<?php
/**
 * Basic mode: when no Gemini key is configured (or Gemini is unreachable) common
 * questions are matched to the same permission-checked tools, so answers still come from
 * real ERP data. It understands set phrasings only — not open conversation.
 */

/** @return array{0:string,1:array}|null tool name and arguments */
function offline_route(string $text): ?array
{
    $t = mb_strtolower(trim($text));
    $has = fn(string $re) => (bool) preg_match('/' . $re . '/u', $t);
    $branch = null;
    foreach (branches_all() as $b) { $first = mb_strtolower(explode(' ', $b['name'])[0]); if ($first !== 'central' && str_contains($t, $first)) { $branch = $b['name']; break; } }
    if (str_contains($t, 'warehouse')) $branch = 'warehouse';
    $B = $branch ? ['branch' => $branch] : [];
    $days = preg_match('/(\d+|seven|thirty|ninety)[\s-]*days?/', $t, $m) ? (int) strtr($m[1], ['seven' => '7', 'thirty' => '30', 'ninety' => '90']) : 0;
    $months = preg_match('/(\d+|three|six|twelve)[\s-]*months?/', $t, $m) ? (int) strtr($m[1], ['three' => '3', 'six' => '6', 'twelve' => '12']) : 0;
    $range = match (true) {
        $has('yesterday') => ['from' => date('Y-m-d', strtotime('-1 day')), 'to' => date('Y-m-d', strtotime('-1 day'))],
        $has('today') => ['from' => date('Y-m-d'), 'to' => date('Y-m-d')],
        $has('last week') => ['from' => date('Y-m-d', strtotime('monday last week')), 'to' => date('Y-m-d', strtotime('sunday last week'))],
        $has('this week') => ['from' => date('Y-m-d', strtotime('monday this week')), 'to' => date('Y-m-d')],
        $has('last month') => ['from' => date('Y-m-01', strtotime('first day of last month')), 'to' => date('Y-m-t', strtotime('last day of last month'))],
        $has('this month') => ['from' => date('Y-m-01'), 'to' => date('Y-m-d')],
        $days > 0 => ['from' => date('Y-m-d', strtotime('-' . ($days - 1) . ' days')), 'to' => date('Y-m-d')],
        default => [],
    };
    $after = fn(string $re) => preg_match('/' . $re . '\s+(?:the |a |an |this )?(.+?)(?:\?|$| in | at )/u', $t, $m) ? trim($m[1]) : '';

    if (preg_match('/^(?:please )?remember(?: that)?\s+(.+)/u', $t)) return ['remember', ['fact' => trim(preg_replace('/^(?:please )?remember(?: that)?\s+/i', '', $text))]];
    if (preg_match('/\b(inv-?\d+|[a-z]{3}-inv-\d+)\b/', $t, $m) && $has('return|refund|exchange|warranty')) return ['return_eligibility', ['invoice_number' => strtoupper($m[1])]];
    if ($has('briefing|needs? (my )?attention|what.*(issues|should i do)')) return ['daily_briefing', []];
    if ($has('how (accurate|reliable)|forecast accuracy')) return ['forecast_accuracy', []];
    if ($has('cash') && $has('forecast|predict|project|next|will')) return ['forecast_cashflow', []];
    if ($has('churn|going to leave|likely to (leave|stop)|not (come|coming) back')) return ['churn_risk', []];
    if ($has('what should (we|i) do|recommend|priorit')) return ['recommended_actions', $B];
    if ($has('what (should|do) (we|i) (need to )?order|reorder plan')) return ['reorder_recommendations', $B];
    if ($has('forecast|predict|will (we )?sell|expect') && $has('revenue|sales|turnover') && !preg_match('/(?:of|for) (?!the next|next)[a-z0-9]/', $t)) return ['forecast_sales', $B + ['days' => $days ?: 30]];
    if ($has('forecast|predict|will (we )?sell|demand')) { $p = preg_match('/(?:sell|of|for) (?:the )?(?!next)([a-z0-9][a-z0-9 \-"]{3,}?)(?: in | over | next|\?|$)/', $t, $m) ? trim($m[1]) : ''; return ['forecast_demand', $B + ['days' => $days ?: 14] + ($p !== '' && search_variants($p) ? ['product' => $p] : [])]; }
    if ($has('running out|run out|stock.?out|reorder|at risk|replenish')) return preg_match('/(?:order|replenish|reorder)\s+(?:more\s+)?(?!this|next|soon|list)([a-z0-9 \-]{4,})/', $t, $m) && !$has('which|what') ? ['replenishment_plan', ['product' => trim($m[1], ' ?')]] : ['stockout_risk', ['days' => $days ?: 7] + $B];
    if ($has('fulfil|no stock.*(order|collect)|collect(ion)? in') && preg_match('/\b([a-z]*-?ord-\d+)\b/', $t, $m)) return ['fulfilment_options', ['order_number' => strtoupper($m[1])]];
    if ($has('out of stock.*(available|but)|excess stock|transfer|redistribut')) return ['transfer_opportunities', $branch ? ['to_branch' => $branch] : []];
    if ($has('not sold|haven.t sold|no sales|slow.?mov|dead stock')) return ['slow_movers', ['days' => $days ?: 30] + $B];
    if ($has('days of stock|overstock')) return ['slow_movers', ['cover_days' => $days ?: 90] + $B];
    if ($has('promot|discount') && $has('perform|result')) return ['promotion_performance', []];
    if ($has('promot')) return ['promotion_candidates', $B];
    if ($has('(missing|no|without).*(image|description|photo)|incomplete product')) return ['catalog_quality', []];
    if ($has('low stock|running low|below reorder')) return ['stock_levels', ['filter' => 'low'] + $B];
    if ($has('out of stock')) return ['stock_levels', ['filter' => 'out'] + $B];
    if ($has('(awaiting|waiting).*(pick)|picking|due for delivery|pending orders|online orders')) return ['order_list', ['status' => $has('pick') ? 'confirmed' : 'open', 'due' => $has('tomorrow') ? 'tomorrow' : 'any'] + $B];
    if ($has('overdue.*purchase|purchase orders?.*overdue|late deliver')) return ['purchasing_status', ['filter' => 'overdue']];
    if ($has('requisition|approval')) return ['purchasing_status', ['filter' => 'requisitions']];
    if ($has('price.*(increase|change|rise)|(increased|raised).*price')) return ['supplier_price_changes', ['months' => $months ?: 3]];
    if ($has('delivery performance|best.*supplier|supplier.*(perform|reliab)')) return ['supplier_performance', preg_match('/(electronics|furniture|personal care|home|kitchen|appliances)/', $t, $m) ? ['category' => $m[1]] : []];
    if ($has('compare.*(price|supplier)') && ($p = $after('(?:price[s]? (?:of|for))'))) return ['supplier_overview', ['product' => $p]];
    if ($has('invoices?.*due|due.*(payment|invoice)|outstanding supplier|supplier payments')) return ['supplier_payables', ['days' => $days ?: ($has('outstanding') ? 90 : 7)]];
    if ($has('mismatch|discrepan|duplicate|unusual')) return ['finance_checks', []];
    if ($has('customers?.*(owe|overdue|balance)|receivable')) return ['customer_receivables', []];
    if ($has('expense')) return ['expense_analysis', $range];
    if ($has('gross profit') && $has('why|declin|drop|fell|decrease')) return ['gross_profit_analysis', $range ?: ['from' => date('Y-m-01'), 'to' => date('Y-m-d')]];
    if ($has('profit|p&l|cash flow|financial')) return $has('categor') ? ['sales_report', ['group_by' => 'category', 'sort_by' => 'gross_profit'] + $range] : ['finance_summary', $range];
    if ($has('90 days|haven.t (bought|purchased)|not purchased|inactive customer|lapsed') && $has('customer')) return ['customer_segment', ['segment' => 'inactive', 'param' => (string) ($days ?: 90)]];
    if (preg_match('/bought (?:a |an )?([a-z ]+?) but not (?:a |an )?([a-z ]+)/', $t, $m) || preg_match('/purchased (?:a |an )?([a-z ]+?) but not (?:a |an )?([a-z ]+)/', $t, $m)) return ['customer_segment', ['segment' => 'cross_sell', 'param' => rtrim(trim($m[1]), 's') . '|' . rtrim(trim($m[2], ' ?'), 's')]];
    if ($has('(high.?value|best|top|frequent|loyal) customers')) return ['customer_segment', ['segment' => $has('frequent') ? 'frequent' : ($has('loyal') ? 'loyalty' : 'high_value')]];
    if ($has('(history|profile).*(customer|of)|customer.*history') && ($p = $after('(?:history (?:of|for)|customer)'))) return ['find_customer', ['query' => $p]];
    if ($has('underperform|why.*(sales|branch)|compare.*(branch|store|colombo|kandy|galle)') && !$has('online')) return $months >= 2 ? ['branch_report', ['months' => $months]] : ['compare_branches', $range ?: ['from' => date('Y-m-d', strtotime('-29 days')), 'to' => date('Y-m-d')]];
    if ($has('report.*(branch|store)|six months|inventory turnover')) return ['branch_report', ['months' => $months ?: 6]];
    if ($has('online') && $has('sales|compare|store')) return ['compare_channels', $range];
    if ($has('drawer|cash.*shift')) return ['cash_drawer', $B];
    if ($has('staff|roster|shift')) return ['staffing_check', $B];
    if ($has('warranty|return policy|price of|do we have|in stock')) { $p = $after('(?:warranty (?:on|for|of)|price of|do we have|have|for)'); if ($p !== '') return ['product_info', ['product' => $p]]; }
    if ($has('top|best.?sell|selling')) return ['sales_report', ['group_by' => 'product', 'sort_by' => $has('profit') ? 'gross_profit' : 'units', 'limit' => preg_match('/top (\d+)/', $t, $m) ? (int) $m[1] : 10] + ($range ?: []) + $B];
    if ($has('categor')) return ['sales_report', ['group_by' => 'category', 'sort_by' => $has('profit') ? 'gross_profit' : 'revenue'] + $range + $B];
    if ($has('branch|store') && $has('best|perform')) return ['sales_report', ['group_by' => 'branch'] + ($range ?: ['from' => date('Y-m-01'), 'to' => date('Y-m-d')])];
    if ($has('sales|revenue|sold')) return ['sales_report', ['group_by' => ($range && ($range['from'] ?? '') === ($range['to'] ?? '')) ? 'category' : 'day'] + $range + $B];
    if ($has('supplier')) return ['supplier_overview', []];
    return null;
}

function offline_answer(string $text, int $conversationId, array &$turn): string
{
    $hint = "Try one of these:\n- Which products are at risk of running out in the next 7 days?\n- Compare our Colombo, Kandy and Galle stores this month\n- Which supplier invoices are due this week?\n- Which customers have not purchased in 90 days?";
    $route = offline_route($text);
    if (!$route) return "I'm running in **basic mode**, which understands common business questions only. Add a Gemini API key (`GEMINI_API_KEY` in `.env`) for full conversation and actions.\n\n$hint";
    // "Compare today with yesterday" needs two periods.
    if ($route[0] === 'sales_report' && preg_match('/today.*yesterday|yesterday.*today/i', $text)) {
        if (!isset(ai_tools_for_user()['sales_report'])) return 'You do not have permission to see sales figures.';
        $a = sales_totals(date('Y-m-d'), date('Y-m-d'), scope_branch([])); $b = sales_totals(date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day')), scope_branch([]));
        $turn['steps'][] = ['tool' => 'sales_report', 'agent' => 'Sales Agent'];
        $turn['blocks'][] = b_chart('Revenue: yesterday vs today', ['Yesterday', 'Today'], [$b['revenue'], $a['revenue']]);
        return 'Today: **' . format_money($a['revenue']) . '** from ' . $a['orders'] . ' orders (so far). Yesterday: **' . format_money($b['revenue']) . '** from ' . $b['orders'] . ' orders.';
    }
    $out = ai_call_tool($route[0], $route[1], $conversationId, $turn);
    if (isset($out['error'])) return $out['error'];
    if (isset($out['result']['action_id'])) { $r = $out['result']; return $r['status'] === 'executed' ? (string) $r['outcome'] : 'I prepared this for your approval: **' . $r['title'] . '**'; }
    return end($turn['summaries']) ?: 'No results.';
}
