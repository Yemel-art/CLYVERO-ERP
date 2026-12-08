<!doctype html>
<html><head><meta charset="utf-8"><style>
@page{margin:18px 20px}body{font-family:DejaVu Sans,Arial,sans-serif;font-size:8px;color:#111}h1{font-size:16px;text-align:center;margin:0}h2{font-size:11px;text-align:center;margin:0 0 8px}.header{border-bottom:2px solid #111;padding-bottom:5px;margin-bottom:7px}.meta{display:grid;grid-template-columns:1fr 1fr;line-height:1.55;margin-bottom:8px}table{width:100%;border-collapse:collapse;table-layout:fixed}th,td{border:1px solid #222;padding:3px 2px;text-align:center;vertical-align:middle;word-wrap:break-word}th{background:#d9d9d9}.subject{text-align:left}.total{font-weight:bold;background:#bdeff0}.final{font-weight:bold;background:#d9d9d9}.summary{margin-top:8px;border:1px solid #222;padding:6px;display:grid;grid-template-columns:1fr 1fr 1fr;line-height:1.6}
</style></head><body>
<div class="header"><h1>ANNUAL REPORT CARD</h1><h2>BULLETIN ANNUEL</h2></div>
<div class="meta"><div><b>Student:</b> {{ $data['student']['full_name'] }}<br><b>Registration number:</b> {{ $data['student']['admission_number'] ?? '-' }}</div><div><b>Class:</b> {{ $data['student']['class'] }}<br><b>School year:</b> {{ $data['student']['academic_year'] }}</div></div>
@php($columns = $data['evaluation_columns'] ?? [])
<table><thead><tr><th rowspan="2" style="width:18%">Disciplines</th>@foreach($data['terms'] as $term)<th colspan="{{ max(1, collect($columns)->where('term_id',$term['id'])->count()) }}">{{ strtoupper($term['name']) }}</th>@endforeach<th rowspan="2">Note/20</th><th rowspan="2">Coef</th><th rowspan="2">Total</th><th rowspan="2" style="width:11%">Appreciation</th><th rowspan="2" style="width:14%">Professor's visa</th></tr><tr>@foreach($data['terms'] as $term)@forelse(collect($columns)->where('term_id',$term['id']) as $column)<th>{{ $column['label'] }}</th>@empty<th>-</th>@endforelse @endforeach</tr></thead><tbody>
@foreach($data['subjects'] as $subject)
@php($marks = collect($subject['assessments'])->pluck('average')->filter(fn($v) => $v !== null))
@php($weighted = collect($subject['assessments'])->pluck('weighted')->filter(fn($v) => $v !== null)->sum())
<tr><td class="subject">{{ strtoupper($subject['name']) }}</td>@foreach($columns as $column)<td>{{ optional(collect($subject['assessments'])->first(fn($a) => $a['term_id'] === $column['term_id'] && ($a['column_label'] ?? $a['title']) === $column['label']))['average'] ?? '' }}</td>@endforeach<td>{{ $marks->count() ? number_format($marks->avg(), 2) : '0' }}</td><td>{{ $subject['coefficient'] }}</td><td>{{ number_format((float)$weighted, 2) }}</td><td>{{ $marks->count() ? ($marks->avg() >= 10 ? 'Pass' : 'Needs improvement') : '' }}</td><td>...</td></tr>
@if($loop->last || ($data['subjects'][$loop->index + 1]['group'] ?? null) !== $subject['group'])
@php($total = $data['group_totals'][$subject['group']] ?? ['weighted_total'=>0,'average'=>null])
<tr class="total"><td colspan="{{ 1 + count($columns) }}">TOTAL GROUP {{ $subject['group'] }}</td><td>{{ $total['average'] === null ? '-' : number_format($total['average'], 2) }}</td><td></td><td>{{ number_format((float)$total['weighted_total'], 2) }}</td><td colspan="2"></td></tr>
@endif
@endforeach
@php($overallWeighted = collect($data['group_totals'])->sum('weighted_total'))
<tr class="final"><td colspan="{{ 1 + count($columns) }}">TOTALS</td><td></td><td></td><td>{{ number_format((float)$overallWeighted, 2) }}</td><td colspan="2"></td></tr></tbody></table>
<div class="summary"><div><b>Student result</b><br>Total points: {{ number_format((float)$overallWeighted, 2) }}<br>Average: {{ number_format((float)collect($data['group_totals'])->avg('average'), 2) }}</div><div><b>Class result</b><br>Sequence columns reflect saved grade sheets.</div><div><b>Remarks</b><br>Subject and group results are calculated automatically.</div></div>
</body></html>
