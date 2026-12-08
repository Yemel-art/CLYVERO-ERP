<!doctype html>
<html><head><meta charset="utf-8"><style>
body{font-family:DejaVu Sans,Arial,sans-serif;font-size:10px;color:#111}h1{font-size:18px;text-align:center;margin:0 0 8px}h2{font-size:12px;margin:10px 0 4px;background:#e5e7eb;padding:4px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #555;padding:4px}th{background:#f3f4f6}.total{font-weight:bold;background:#e5e7eb}.meta{margin-bottom:8px}
</style></head><body>
<h1>ANNUAL REPORT CARD</h1>
<div class="meta"><b>Student:</b> {{ $data['student']['full_name'] }} &nbsp; <b>Matricule:</b> {{ $data['student']['admission_number'] ?? '-' }} &nbsp; <b>Class:</b> {{ $data['student']['class'] }} &nbsp; <b>Academic year:</b> {{ $data['student']['academic_year'] }}</div>
<table><thead><tr><th>Group</th><th>Subject</th><th>Code</th><th>Evaluation / Sequence</th><th>Term</th><th>Mark /20</th><th>Coefficient</th><th>Weighted</th><th>Remark</th></tr></thead><tbody>
@foreach($data['subjects'] as $subject)
  <tr><td>{{ $subject['group'] }}</td><td><b>{{ $subject['name'] }}</b></td><td>{{ $subject['code'] }}</td><td colspan="6">Coefficient: {{ $subject['coefficient'] }}</td></tr>
  @forelse($subject['assessments'] as $assessment)
    @php($mark = $assessment['average'])
    <tr><td>{{ $subject['group'] }}</td><td>{{ $subject['name'] }}</td><td>{{ $subject['code'] }}</td><td>{{ $assessment['title'] }}</td><td>{{ collect($data['terms'])->firstWhere('id', $assessment['term_id'])['name'] ?? '' }}</td><td>{{ $mark === null ? '-' : number_format($mark, 2) }}</td><td>{{ $assessment['coefficient'] }}</td><td>{{ $assessment['weighted'] ?? '-' }}</td><td>{{ $mark === null ? 'No published grades' : ($mark >= 10 ? 'Pass' : 'Needs improvement') }}</td></tr>
  @empty
    <tr><td>{{ $subject['group'] }}</td><td>{{ $subject['name'] }}</td><td>{{ $subject['code'] }}</td><td colspan="6">No published grades</td></tr>
  @endforelse
@endforeach
@foreach([1,2,3] as $group)
  @php($total = $data['group_totals'][$group] ?? ['weighted_total'=>0,'average'=>null])
  <tr class="total"><td colspan="5">GROUP {{ $group }} TOTAL</td><td>{{ $total['average'] === null ? '-' : number_format($total['average'], 2) }}</td><td></td><td>{{ number_format((float)$total['weighted_total'], 2) }}</td><td></td></tr>
@endforeach
</tbody></table></body></html>
