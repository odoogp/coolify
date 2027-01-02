<?php

namespace App\Support;

use App\Models\GetOdooDocumentTemplate;
use DomainException;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/**
 * The receipt as HTML the owner can edit. It only knows {{ variable }} and {{#if variable}}…{{/if}}:
 * it never runs PHP or Blade, and the PDF never loads anything from the internet.
 */
class GetOdooReceiptTemplate
{
    public const KEY = 'receipt';

    public const MAX_LENGTH = 200000;

    /** Variable name => what it is, in English for __(). */
    public const VARIABLES = [
        'logo' => 'GetCloud logo, for the src of an image',
        'title' => 'Payment receipt, pending charge…',
        'number' => 'Receipt number',
        'date' => 'Invoice date',
        'status' => 'Status',
        'paid' => 'Only for conditions: the invoice is paid',
        'item' => 'What is charged',
        'type' => 'Plan or server',
        'amount' => 'Amount',
        'total_label' => 'Total or total paid',
        'client.name' => 'Organization',
        'client.contact' => 'Contact person',
        'client.email' => 'Email',
        'client.phone' => 'Phone',
        'client.legal_name' => 'Legal name',
        'client.tax_id' => 'Tax ID',
        'client.address' => 'Address',
        'client.city' => 'City',
        'client.country' => 'Country',
        'payment.number' => 'Payment number',
        'payment.date' => 'Payment date',
        'payment.method' => 'Journal',
        'payment.type' => 'Payment type',
        'payment.reference' => 'Payment reference',
    ];

    public static function saved(): ?string
    {
        return GetOdooDocumentTemplate::query()->where('key', self::KEY)->value('html');
    }

    public static function original(): string
    {
        return File::get(resource_path('documents/receipt.html'));
    }

    public static function save(string $html): void
    {
        self::check($html);
        GetOdooDocumentTemplate::query()->updateOrCreate(['key' => self::KEY], ['html' => $html]);
    }

    public static function restore(): void
    {
        GetOdooDocumentTemplate::query()->where('key', self::KEY)->delete();
    }

    /**
     * DomainException messages are written for the screen.
     */
    public static function check(string $html): void
    {
        if (trim($html) === '') {
            throw new DomainException(__('The template is empty.'));
        }

        if (strlen($html) > self::MAX_LENGTH) {
            throw new DomainException(__('The template is too long.'));
        }

        preg_match_all('/\{\{\s*(?:#if\s+)?([^}]*?)\s*\}\}/', $html, $matches);
        $unknown = array_diff(array_unique($matches[1]), array_keys(self::VARIABLES), ['/if']);

        if ($unknown !== []) {
            throw new DomainException(__('These variables do not exist: :names', ['names' => implode(', ', $unknown)]));
        }

        if (preg_match('/\{\{\s*(#if|\/if)/', self::conditions($html, [])) === 1) {
            throw new DomainException(__('A condition is open without its {{/if}}, or the other way around.'));
        }
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function html(string $template, array $values): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([\w.]+)\s*\}\}/',
            fn (array $match): string => e($values[$match[1]] ?? ''),
            self::conditions($template, $values),
        );
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function pdf(string $template, array $values): string
    {
        $cache = storage_path('framework/cache/documents');
        File::ensureDirectoryExists($cache);

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot([$cache]);
        $options->setFontCache($cache);
        $options->setTempDir($cache);
        $options->setDefaultFont('Helvetica');

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $pdf->loadHtml(self::html($template, $values), 'UTF-8');
        $pdf->render();

        return (string) $pdf->output();
    }

    public static function logo(): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode((string) @file_get_contents(public_path('brand/icono-app.svg')));
    }

    /**
     * Invented data for the preview.
     *
     * @return array<string, string>
     */
    public static function sample(): array
    {
        return [
            'logo' => self::logo(),
            'title' => __('Payment receipt'),
            'number' => 'P-00042',
            'date' => now()->isoFormat('D MMM YYYY'),
            'status' => __('Paid'),
            'paid' => '1',
            'item' => 'Plan Negocio',
            'type' => __('Organization plan'),
            'amount' => '$50.00',
            'total_label' => __('Total paid'),
            'client.name' => 'Florería Luna',
            'client.contact' => 'Ana Martínez',
            'client.email' => 'ana@ejemplo.com',
            'client.phone' => '2222 0000',
            'client.legal_name' => 'Florería Luna, S.A. de C.V.',
            'client.tax_id' => '0000-000000-000-0',
            'client.address' => 'Calle Las Flores 12',
            'client.city' => 'San Salvador',
            'client.country' => 'El Salvador',
            'payment.number' => 'PAG-00042',
            'payment.date' => now()->isoFormat('D MMM YYYY'),
            'payment.method' => 'Transferencia',
            'payment.type' => __('Wire transfer'),
            'payment.reference' => '123456',
        ];
    }

    /**
     * Innermost conditions first, so they can be nested.
     *
     * @param  array<string, string>  $values
     */
    private static function conditions(string $html, array $values): string
    {
        $pattern = '/\{\{\s*#if\s+([\w.]+)\s*\}\}((?:(?!\{\{\s*#if).)*?)\{\{\s*\/if\s*\}\}/s';

        do {
            $html = (string) preg_replace_callback(
                $pattern,
                fn (array $match): string => ($values[$match[1]] ?? '') !== '' ? $match[2] : '',
                $html,
                -1,
                $count,
            );
        } while ($count > 0);

        return $html;
    }
}
