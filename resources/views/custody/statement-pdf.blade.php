{{-- .206: el justificante de un faltante, en PDF (Inventory\CustodyStatement::pdf). --}}
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Justificante</title>
<style>
    body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; color: #111; margin: 28px; }
    h1 { font-size: 18px; margin: 0 0 2px; }
    .muted { color: #666; }
    table { width: 100%; border-collapse: collapse; margin-top: 14px; }
    td, th { padding: 6px 4px; border-bottom: 1px solid #ddd; vertical-align: top; text-align: left; }
    th { font-weight: normal; color: #666; }
    .num { text-align: right; white-space: nowrap; width: 70px; }
    .when { white-space: nowrap; width: 110px; color: #555; }
    .strong td { font-weight: bold; border-top: 1.5px solid #111; }
    .red { color: #b00020; }
</style>
</head>
<body>
    <h1>Justificante · {{ $s['agency'] }}</h1>
    <div>{{ $s['piece'] }}</div>
    <div class="muted">{{ $s['why'] }}</div>
    @if (!empty($s['rider']))
        <div class="muted">Lo tenía el motorizado: {{ $s['rider'] }}</div>
    @endif

    @if ($s['kind'] === 'count')
        <table>
            <tr><th class="when">Cuándo</th><th>Qué pasó</th><th class="num">Piezas</th></tr>
            <tr><td class="when"></td><td><b>Saldo firmado</b> · {{ $s['balance']['text'] }}</td><td class="num"><b>{{ $s['balance']['qty'] }}</b></td></tr>
            @foreach ($s['lines'] as $l)
                <tr><td class="when">{{ $l['at'] }}</td><td>{{ $l['text'] }}</td><td class="num">{{ $l['qty'] > 0 ? '+' . $l['qty'] : $l['qty'] }}</td></tr>
            @endforeach
            <tr class="strong"><td></td><td>Debería haber</td><td class="num">{{ $s['expected'] }}</td></tr>
            <tr><td></td><td>{{ $s['counted_text'] }}</td><td class="num"><b>{{ $s['counted'] }}</b></td></tr>
            <tr class="strong"><td></td><td class="red">Faltan · {{ $s['missing'] }} × ${{ number_format($s['price'], 2, ',', '.') }} (precio de venta)</td><td class="num red">${{ number_format($s['value'], 2, ',', '.') }}</td></tr>
        </table>
    @else
        <table>
            <tr><th class="when">Cuándo</th><th>Qué pasó</th></tr>
            @foreach ($s['history'] as $h)
                <tr><td class="when">{{ $h['when'] }}</td><td>{{ $h['text'] }}</td></tr>
            @endforeach
            <tr class="strong"><td></td><td class="red">No volvió · {{ $s['missing'] }} × ${{ number_format($s['price'], 2, ',', '.') }} (precio de venta) = ${{ number_format($s['value'], 2, ',', '.') }}</td></tr>
        </table>
    @endif
    <p class="muted" style="margin-top: 18px">Generado el {{ $today }} (hora de Venezuela). Cada línea sale de lo que quedó registrado en el sistema: quién lo marcó y cuándo.</p>
</body>
</html>
