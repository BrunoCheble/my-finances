<?php

/*
 * Text as extracted from the real house invoices (PdfTextExtractor), cut to the parts the meter parser reads
 * and without personal data (names, addresses, tax numbers, bank accounts).
 */

const GALP_TEXT = <<<'TXT'
Site: casa.galp.pt
Doc Nº: 100000000001
DATA LIMITE DE 
PAGAMENTO
14 DEZ 2026
Período de Faturação: 21 OUT 2026 a 20 NOV 2026
21/10/2026 - 20/11/2026 Energia Simples (medida)	190 kWh 0,09540000 €/kWh 1	18,13€ 0,00€ 18,13€ 6%
TOTAL	48,99€
Nº de Contador: 000000000000001

Real	Real
20/10/2026	20/11/2026
Cheias
455 kWh
97 kWh
552 kWh
Ponta
432 kWh
38 kWh
470 kWh
Vazio
440 kWh
55 kWh
495 kWh
O Consumo médio de eletricidade é de 132 kWh/mês
TXT;

const CUR_TEXT = <<<'TXT'
Site: curgasnatural.pt
Nº Documento: 100000000002
e pode pagar até
04 JAN 2027
Período de Faturação: 05 NOV 2026 a 04 DEZ 2026
05/11/2026 - 04/12/2026 Energia (estimada)	547 kWh 0,02404500 €/kWh 13,15€	13,15€	23%
Tarifas de Acesso
05/11/2026 - 04/12/2026 Energia (estimada)	547 kWh 0,03985500 €/kWh 21,80€	21,80€	23%
Total	62,02€
LEITURAS / CONSUMOS
Nº de Contador: 00000000000002

Estimada	Estimada
04/11/2026	04/12/2026
Consumo
4952m
3
48m
3
x 11.386345 = 547kWh
5000m
3
O consumo de energia é realizada em kWh
TXT;

// correction invoice: three readings, thousands separator, two consumption lines
const CUR_CORRECTION_TEXT = <<<'TXT'
Site: curgasnatural.pt
Nº Documento: 100000000003
Período de Faturação: 05 OUT 2026 a 04 NOV 2026
Total	19,91€
LEITURAS / CONSUMOS
Nº de Contador: 00000000000002

Real	Real	Estimada
15/08/2026 16/10/2026 04/11/2026
Consumo
4.868m
3
4.923m
3
55
m
3
x 11.253023 =
619
kWh
30
m
3
x 11.095963 =
333
kWh
4.953m
3
O consumo de energia é realizada em kWh
TXT;

const AGUAS_TEXT = <<<'TXT'
3701- 956 S. João da Madeira. *FATURA/RECIBO N.º FTR 0000001/000001
Data de Emissão : 2026/11/17 Data Limite de Pagamento : 2026/12/10	Total da Fatura (€) : 99,83Exm
Contador n.º	Leitura Anterior Leitura Atual
00XX000001	2026/09/09	2026/11/10
1978	2000
Tipo Leitura
Consumo efetivo desde
última leitura
Consumo Estimado
no mês
Empresa	22 (m
3
Tarifa variável água	1 2026/09/102026/11/10Empresa10.333 m
 (62 dias)10.33 0,598 6,18 6
Tarifa variável água	2 2026/09/102026/11/10Empresa11.667 m
 (62 dias)11.67 1,4952 17,44 6
www.aguasdesjoao.pt
TXT;

/** A fictional imported invoice (same consumption pace as the real ones), so a user has a start point. */
function fakeMeterInvoice(App\Models\User $user, string $service): App\Models\MeterInvoice
{
    $data = [
        // 190 kWh in 31 days, closing at 1000 kWh on 20/11
        'electricity' => ['supplier' => 'galp', 'period_start' => '2026-10-21', 'period_end' => '2026-11-20', 'read_from' => '2026-10-20', 'read_on' => '2026-11-20', 'start_value' => 810, 'end_value' => 1000, 'total' => 48.99, 'due_on' => '2026-12-14'],
        // 48 m³ in 30 days, closing at 5000 m³ on 04/12
        'gas' => ['supplier' => 'cur', 'period_start' => '2026-11-05', 'period_end' => '2026-12-04', 'read_from' => '2026-11-04', 'read_on' => '2026-12-04', 'start_value' => 4952, 'end_value' => 5000, 'total' => 62.02, 'due_on' => '2027-01-04', 'conversion_factor' => 11.386345],
        // 22 m³ in 62 days, closing at 2000 m³ on 10/11
        'water' => ['supplier' => 'aguas-sjoao', 'period_start' => '2026-09-10', 'period_end' => '2026-11-10', 'read_from' => '2026-09-09', 'read_on' => '2026-11-10', 'start_value' => 1978, 'end_value' => 2000, 'total' => 99.83, 'due_on' => '2026-12-10'],
    ][$service];

    return App\Models\MeterInvoice::create(['user_id' => $user->id, 'service' => $service, 'document' => 'TEST-' . $service, 'estimated' => false] + $data);
}
