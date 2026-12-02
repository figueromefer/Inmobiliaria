<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\Propiedad;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ReporteMensualPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_pdf_view_uses_the_local_logo_and_identifies_the_cliente(): void
    {
        $html = view('reportes.mensual_pdf', $this->reportData())->render();

        $this->assertStringContainsString(public_path('images/logo.png'), $html);
        $this->assertStringNotContainsString('imgages/logo.png', $html);
        $this->assertStringContainsString('Reporte mensual — Cliente PDF', $html);
    }

    public function test_report_views_label_period_and_liquidation_dates(): void
    {
        $data = $this->reportData();
        $pdfHtml = view('reportes.mensual_pdf', $data)->render();
        $webHtml = $this->renderWebReport($data);

        $this->assertStringContainsString('Periodo / fecha a la que corresponde', $pdfHtml);
        $this->assertStringContainsString('Fecha de liquidación', $pdfHtml);
        $this->assertStringContainsString('15/09/2026', $pdfHtml);
        $this->assertStringContainsString('Periodo / fecha a la que corresponde', $webHtml);
        $this->assertStringContainsString('Fecha de liquidación', $webHtml);
        $this->assertStringContainsString('2026-09-15', $webHtml);
    }

    public function test_liquidation_date_column_is_omitted_when_no_renta_has_one(): void
    {
        $data = $this->reportData();
        $data['rentasRecabadas']->each(function (Movimiento $movimiento) {
            $movimiento->fecha_liquidacion = null;
        });

        $this->assertStringNotContainsString('Fecha de liquidación', view('reportes.mensual_pdf', $data)->render());
        $this->assertStringNotContainsString('Fecha de liquidación', $this->renderWebReport($data));
    }

    public function test_section_subtotals_are_rendered_in_web_and_pdf_without_changing_summary(): void
    {
        $data = $this->reportData();
        $expected = number_format((float) $data['rentasRecabadas']->sum('importe'), 2);
        foreach ([$this->renderWebReport($data), view('reportes.mensual_pdf', $data)->render()] as $html) {
            $this->assertMatchesRegularExpression('/SUBTOTAL<\/strong><\/td><td[^>]*><strong>\$'.preg_quote($expected, '/').'/', $html);
            $this->assertStringContainsString('Mes correspondiente', $html);
        }
    }

    public function test_all_monetary_subtotals_align_with_the_importe_header_in_web_and_pdf(): void
    {
        foreach ([true, false] as $hasLiquidation) {
            $data = $this->reportData();
            if (! $hasLiquidation) {
                $data['rentasRecabadas']->each(fn (Movimiento $m) => $m->fecha_liquidacion = null);
            }
            foreach (['rentasAdelantadas', 'pagosExtras', 'gastosCliente', 'gastosPropiedad', 'igualas', 'pagosCliente', 'pagosClienteDa'] as $section) {
                $data[$section] = $data['rentasRecabadas']->map(fn ($movement) => clone $movement);
            }

            foreach ([$this->renderWebReport($data), view('reportes.mensual_pdf', $data)->render()] as $html) {
                $dom = new \DOMDocument();
                $previous = libxml_use_internal_errors(true);
                $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                $xpath = new \DOMXPath($dom);
                $tables = $xpath->query('//table[thead//th[normalize-space(.)="Importe"]]');
                $this->assertCount(8, $tables);
                foreach ($tables as $table) {
                    $headers = $xpath->query('./thead//th', $table);
                    $amountColumn = null;
                    foreach ($headers as $index => $header) {
                        if (trim($header->textContent) === 'Importe') $amountColumn = $index;
                    }
                    $rows = $xpath->query('./tbody/tr[td/strong[normalize-space(.)="SUBTOTAL"]]', $table);
                    $this->assertCount(1, $rows);
                    $cells = $xpath->query('./td', $rows->item(0));
                    $column = 0;
                    $subtotalColumn = null;
                    foreach ($cells as $cell) {
                        if (str_contains($cell->textContent, '$1,000.00')) $subtotalColumn = $column;
                        $column += max(1, (int) $cell->getAttribute('colspan'));
                    }
                    $this->assertSame($amountColumn, $subtotalColumn, 'El subtotal debe quedar bajo Importe.');
                    $this->assertSame($headers->length, $column, 'El subtotal debe ocupar todas las columnas.');
                }
            }
        }
    }

    public function test_summary_hides_numeric_zeroes_but_keeps_positive_and_negative_values(): void
    {
        $data = $this->reportData([
            'ingresos_efectivo' => 0,
            'total_depositos' => 1234.5,
            'gastos_efectivo' => -50,
            'total_despues_gastos' => '0.00',
        ]);

        foreach (['reportes.mensual', 'reportes.mensual_pdf'] as $view) {
            $html = $view === 'reportes.mensual'
                ? $this->renderWebReport($data)
                : view($view, $data)->render();

            $this->assertStringNotContainsString('INGRESOS DEL PERIODO', $html);
            $this->assertStringNotContainsString('TOTAL DESPUÉS DE GASTOS', $html);
            $this->assertStringContainsString('TOTAL DEPOSITOS', $html);
            $this->assertStringContainsString('$1,234.50', $html);
            $this->assertStringContainsString('TOTAL DE GASTOS', $html);
            $this->assertStringContainsString('$-50.00', $html);
        }
    }

    public function test_report_views_show_informative_total_transfers(): void
    {
        $data = $this->reportData(['total_transferencias' => 8000]);

        foreach (['reportes.mensual', 'reportes.mensual_pdf'] as $view) {
            $html = $view === 'reportes.mensual'
                ? $this->renderWebReport($data)
                : view($view, $data)->render();

            $this->assertStringContainsString('TOTAL TRANSFERENCIAS (INFORMATIVO; DEPOSITADAS DIRECTAMENTE AL CLIENTE)', $html);
            $this->assertStringContainsString('$8,000.00', $html);
        }
    }

    public function test_non_zero_summary_rows_keep_their_original_visual_emphasis(): void
    {
        $data = $this->reportData([
            'total_despues_gastos' => 900,
            'iguala' => 100,
            'saldo_anterior' => 50,
            'total_mes' => 850,
            'saldo_contable' => 950,
            'saldo_liquidado' => 950,
        ]);

        $pdfHtml = view('reportes.mensual_pdf', $data)->render();
        $webHtml = $this->renderWebReport($data);

        foreach ([
            'TOTAL DESPUÉS DE GASTOS',
            'TOTAL IGUALAS / COMISIONES DE ADMINISTRACIÓN',
            'SALDO DE MESES ANTERIORES',
            'TOTAL A PAGAR DEL MES',
        ] as $label) {
            $this->assertMatchesRegularExpression('/<tr class="border-t"><td class="[^\"]*font-semibold[^\"]*">'.preg_quote($label, '/').'/', $webHtml);
            $this->assertMatchesRegularExpression('/<tr class="border-t"><td class="font-semibold">'.preg_quote($label, '/').'/', $pdfHtml);
        }

        foreach (['SALDO CONTABLE FINAL', 'SALDO LIQUIDADO / DISPONIBLE'] as $label) {
            $this->assertMatchesRegularExpression('/<td class="[^\"]*text-lg font-bold[^\"]*">'.preg_quote($label, '/').'/', $webHtml);
            $this->assertMatchesRegularExpression('/<td class="text-lg font-bold">'.preg_quote($label, '/').'/', $pdfHtml);
        }
    }

    public function test_short_and_long_reports_render_as_pdfs_with_the_closing_block_kept_together(): void
    {
        $short = Pdf::loadView('reportes.mensual_pdf', $this->reportData());
        $shortOutput = $short->output();
        $long = Pdf::loadView('reportes.mensual_pdf', $this->reportData([], 80));
        $longOutput = $long->output();
        $html = view('reportes.mensual_pdf', $this->reportData([], 80))->render();

        $this->assertStringStartsWith('%PDF-', $shortOutput);
        $this->assertStringStartsWith('%PDF-', $longOutput);
        $this->assertGreaterThan(1, $long->getDomPDF()->getCanvas()->get_page_count());
        $this->assertStringContainsString('class="closing-block"', $html);
        $this->assertStringContainsString('page-break-inside: avoid', $html);
        $this->assertStringContainsString('break-inside: avoid', $html);
    }

    private function reportData(array $summaryOverrides = [], int $rentas = 1): array
    {
        $cliente = new Cliente(['nombre' => 'Cliente PDF']);
        $cliente->pk_cliente = 1;
        $propiedad = new Propiedad(['alias' => 'Propiedad PDF']);
        $propiedad->pk_propiedad = 1;

        $movimientos = Collection::times($rentas, function (int $index) use ($cliente, $propiedad) {
            $movimiento = new Movimiento([
                'cliente_id' => $cliente->pk_cliente,
                'propiedad_id' => $propiedad->pk_propiedad,
                'concepto' => 'renta',
                'fecha' => '2026-09-01',
                'fecha_liquidacion' => '2026-09-15',
                'importe' => '1000.00',
                'forma_pago' => 'transferencia',
                'notas' => 'Renta de prueba '.$index,
            ]);
            $movimiento->setRelation('propiedad', $propiedad);

            return $movimiento;
        });

        $summary = array_merge([
            'ingresos_efectivo' => 1000,
            'total_transferencias' => 0,
            'total_depositos' => 0,
            'gastos_efectivo' => 0,
            'total_despues_gastos' => 1000,
            'iguala' => 0,
            'pagos_cliente_mes' => 0,
            'saldo_anterior' => 0,
            'saldo_anterior_contable' => 0,
            'saldo_anterior_liquidado' => 0,
            'total_mes' => 1000,
            'total_incluye_saldos' => 1000,
            'saldo_periodo_contable' => 1000,
            'saldo_periodo_liquidado' => 1000,
            'saldo_contable' => 1000,
            'saldo_liquidado' => 1000,
            'saldo_disponible_para_pago' => 1000,
            'pendiente_por_cobrar' => 0,
            'pendiente_por_pagar_o_liquidar' => 0,
        ], $summaryOverrides);

        return [
            'clientes' => collect([$cliente]),
            'cliente' => $cliente,
            'clienteId' => $cliente->pk_cliente,
            'mes' => '2026-09',
            'reporteFinanciero' => null,
            'rentasRecabadas' => $movimientos,
            'rentasAdelantadas' => collect(),
            'pagosExtras' => collect(),
            'desocupadas' => collect(),
            'gastosCliente' => collect(),
            'gastosPropiedad' => collect(),
            'igualas' => collect(),
            'pagosCliente' => collect(),
            'resumen' => $summary,
        ];
    }

    private function renderWebReport(array $data): string
    {
        $this->actingAs(User::factory()->create());

        return view('reportes.mensual', $data)->render();
    }
}
