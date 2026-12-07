<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; }
    .title { background: #d1d5db; font-size: 14px; font-weight: bold; text-align: center; padding: 4px; }
    .company { font-size: 15px; text-align: center; margin-top: 6px; }
    .data td { padding: 3px 4px; }
    .k { font-weight: bold; }
    h2 { font-size: 11px; margin: 8px 0 2px; }
    .items { margin-top: 12px; }
    .items th, .items td { border: 1px solid #111827; padding: 4px 5px; text-align: left; }
    .items th { font-size: 9px; }
    .items .n { text-align: right; }
    .box { display: inline-block; width: 13px; height: 13px; line-height: 13px; border: 1px solid #111827; text-align: center; font-weight: bold; }
    .signs { margin-top: 36px; }
    .signs td { width: 33%; padding: 0 10px; vertical-align: bottom; }
    .signs .image { height: 62px; text-align: center; }
    .signs img { max-height: 60px; max-width: 150px; }
    .signs .line { border-top: 1px solid #111827; padding-top: 3px; font-size: 9px; height: 42px; }
</style>
</head>
<body>
    <table>
        <tr>
            <td style="width: 38%;">@if ($logo)<img src="{{ $logo }}" alt="" style="max-height: 70px; max-width: 190px;">@endif</td>
            <td>
                <div class="title">SOLICITUD DE COTIZACIÓN</div>
                <div class="company">{{ $tenant->company_name }}</div>
                <div class="company" style="margin-top: 0;"><strong>RUC:</strong> {{ $tenant->ruc }}</div>
            </td>
        </tr>
    </table>
    <div style="border-bottom: 2px solid #111827; padding: 6px 0; margin-bottom: 6px;"><strong>{{ $tenant->address }}</strong></div>

    <table class="data">
        <tr><td class="k" style="width: 27%;">Fecha solicitud:</td><td style="width: 28%;">{{ $date }}</td><td class="k" style="width: 20%;">Según # requerimiento:</td><td>{{ $s['requisition'] }}</td></tr>
        <tr><td class="k">Nro. de solicitud de cotización:</td><td colspan="3"><strong>{{ $number }}</strong></td></tr>
        <tr><td class="k">Condición de pago:</td><td colspan="3">{{ $s['payment_terms'] }}</td></tr>
    </table>

    <h2>PROVEEDOR</h2>
    <table class="data">
        @foreach (['Raz. Soc.' => 'name', 'RUC' => 'ruc', 'Dirección' => 'address', 'Teléfono' => 'phone', 'Correo' => 'email'] as $label => $field)
            <tr><td class="k" style="width: 14%;">{{ $label }}:</td><td>{{ $s['supplier'][$field] }}</td></tr>
        @endforeach
    </table>

    @foreach (collect($s['items'])->groupBy('kind')->sortKeys() as $kind => $lines)
        <table class="items">
            <thead><tr>
                <th style="width: 30%;">{{ $kind === 'service' ? 'SERVICIO' : 'PRODUCTO' }}</th><th style="width: 24%;">DETALLE</th>
                <th style="width: 20%;">UNIDAD MED.</th><th class="n" style="width: 8%;">CANT.</th><th>PLACA / REF.</th>
            </tr></thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr>
                        <td>{{ $line['name'] }}</td><td>{{ $line['detail'] }}</td><td>{{ $line['unit'] }}</td>
                        <td class="n">{{ rtrim(rtrim(number_format($line['quantity'], 3, '.', ','), '0'), '.') }}</td><td>{{ $line['reference'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach

    <table class="data" style="margin-top: 10px;">
        <tr><td class="k" style="width: 17%;">Observación:</td><td>{{ $s['notes'] }}</td></tr>
        <tr><td class="k">Entrega:</td><td>
            <span class="box">{{ $s['delivery_mode'] === 'pickup' ? 'X' : '' }}</span> Recojo en tienda &nbsp;&nbsp;&nbsp;
            <span class="box">{{ $s['delivery_mode'] === 'delivery' ? 'X' : '' }}</span> Envío a domicilio
        </td></tr>
        @if ($s['delivery_mode'] === 'delivery')
            <tr><td class="k">Lugar de entrega:</td><td><strong>{{ $s['delivery_place'] }}</strong></td></tr>
        @endif
    </table>

    <table class="signs">
        <tr>
            @foreach ($signs as $label => [$name, $image])
                <td>
                    <div class="image">@if ($image)<img src="{{ $image }}" alt="">@endif</div>
                    <div class="line">{{ $label }}:<br><strong>{{ $name }}</strong></div>
                </td>
            @endforeach
            <td>
                <div class="image"></div>
                <div class="line">Recibido por:<br>DNI:<br>Fecha y hora:</div>
            </td>
        </tr>
    </table>
</body>
</html>
