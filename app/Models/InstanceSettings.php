<?php

namespace App\Models;

use App\Support\SanitizeTermsHtml;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Once;
use Spatie\Url\Url;

class InstanceSettings extends Model
{
    protected $attributes = [
        'is_dashboard_force_https_enabled' => true,
    ];

    protected $fillable = [
        'public_ipv4',
        'public_ipv6',
        'fqdn',
        'public_port_min',
        'public_port_max',
        'do_not_track',
        'is_auto_update_enabled',
        'is_registration_enabled',
        'next_channel',
        'smtp_enabled',
        'smtp_from_address',
        'smtp_from_name',
        'smtp_recipients',
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'smtp_password',
        'smtp_timeout',
        'smtp_ehlo_domain',
        'resend_enabled',
        'resend_api_key',
        'is_dns_validation_enabled',
        'custom_dns_servers',
        'domain_connect_private_key',
        'instance_name',
        'platform_logo',
        'terms_and_conditions_html',
        'is_api_enabled',
        'allowed_ips',
        'auto_update_frequency',
        'update_check_frequency',
        'new_version_available',
        'instance_timezone',
        'helper_version',
        'disable_two_step_confirmation',
        'is_sponsorship_popup_enabled',
        'dev_helper_version',
        'is_wire_navigate_enabled',
        'is_mcp_server_enabled',
        'webhook_allowed_internal_hosts',
        'webhook_allow_localhost',
        'avatar_storage_type',
        'avatar_s3_storage_id',
        'is_dashboard_force_https_enabled',
        'github_app_name',
        'github_app_icon',
        'whatsapp_support_number',
        'turnstile_site_key',
        'turnstile_secret_key',
        'public_website_url',
        'odoo_base_domain',
        'odoo_owner_repository',
        'odoo_owner_branch',
        'odoo_owner_github_app_id',
        'odoo_mail_daily_limit',
        'getodoo_hetzner_token_id',
        'getodoo_eur_usd_rate',
        'getodoo_tax_percent',
        'getodoo_margin_percent',
        'wompi_client_id',
        'wompi_client_secret',
        'n1co_secret',
        'n1co_webhook_secret',
        'n1co_sandbox',
        'n1co_charges',
        'n1co_location_id',
        'n1co_server_charge_mode',
        'n1co_client_id',
        'n1co_client_secret',
        'bank_transfer_instructions',
        'clients_can_connect_servers',
        'cloudflare_api_token',
        'cloudflare_account_id',
        'cloudflare_zone_id',
        'cloudflare_tunnel_domain',
    ];

    protected $hidden = [
        'smtp_from_address',
        'smtp_from_name',
        'smtp_recipients',
        'smtp_host',
        'smtp_username',
        'smtp_password',
        'resend_api_key',
        'domain_connect_private_key',
        'sentinel_token',
        'wompi_client_secret',
        'n1co_secret',
        'n1co_webhook_secret',
        'n1co_client_secret',
        'cloudflare_api_token',
    ];

    protected $casts = [
        'smtp_enabled' => 'boolean',
        'smtp_from_address' => 'encrypted',
        'smtp_from_name' => 'encrypted',
        'smtp_recipients' => 'encrypted',
        'smtp_host' => 'encrypted',
        'smtp_port' => 'integer',
        'smtp_username' => 'encrypted',
        'smtp_password' => 'encrypted',
        'smtp_timeout' => 'integer',

        'resend_enabled' => 'boolean',
        'resend_api_key' => 'encrypted',
        'domain_connect_private_key' => 'encrypted',
        'wompi_client_secret' => 'encrypted',
        'n1co_secret' => 'encrypted',
        'n1co_webhook_secret' => 'encrypted',
        'n1co_sandbox' => 'boolean',
        'n1co_charges' => 'boolean',
        'n1co_location_id' => 'integer',
        'n1co_server_charge_mode' => 'string',
        'n1co_client_secret' => 'encrypted',
        'clients_can_connect_servers' => 'boolean',
        'cloudflare_api_token' => 'encrypted',
        'turnstile_secret_key' => 'encrypted',

        'allowed_ip_ranges' => 'array',
        'is_auto_update_enabled' => 'boolean',
        'auto_update_frequency' => 'string',
        'update_check_frequency' => 'string',
        'sentinel_token' => 'encrypted',
        'is_wire_navigate_enabled' => 'boolean',
        'is_mcp_server_enabled' => 'boolean',
        'webhook_allowed_internal_hosts' => 'array',
        'webhook_allow_localhost' => 'boolean',
        'is_dashboard_force_https_enabled' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::created(function () {
            Once::flush();
        });

        static::updated(function ($settings) {
            // Clear once() cache so subsequent calls get fresh data
            Once::flush();

            // Clear trusted hosts cache when FQDN changes
            if ($settings->wasChanged('fqdn')) {
                \Cache::forget('instance_settings_fqdn_host');
            }
        });
    }

    public function fqdn(): Attribute
    {
        return Attribute::make(
            set: function ($value) {
                if ($value) {
                    $url = Url::fromString($value);
                    $host = $url->getHost();

                    return $url->getScheme().'://'.$host;
                }
            }
        );
    }

    public function updateCheckFrequency(): Attribute
    {
        return Attribute::make(
            set: function ($value) {
                return translate_cron_expression($value);
            },
            get: function ($value) {
                return translate_cron_expression($value);
            }
        );
    }

    public function autoUpdateFrequency(): Attribute
    {
        return Attribute::make(
            set: function ($value) {
                return translate_cron_expression($value);
            },
            get: function ($value) {
                return translate_cron_expression($value);
            }
        );
    }

    public static function get()
    {
        return once(fn () => InstanceSettings::findOrFail(0));
    }

    public function hasTermsAndConditions(): bool
    {
        return SanitizeTermsHtml::isPresent($this->terms_and_conditions_html);
    }

    public function sanitizedTermsAndConditionsHtml(): string
    {
        return SanitizeTermsHtml::clean($this->terms_and_conditions_html);
    }

    // public function getRecipients($notification)
    // {
    //     $recipients = data_get($notification, 'emails', null);
    //     if (is_null($recipients) || $recipients === '') {
    //         return [];
    //     }

    //     return explode(',', $recipients);
    // }

    public function getTitleDisplayName(): string
    {
        $instanceName = $this->instance_name;
        if (! $instanceName) {
            return '';
        }

        return "[{$instanceName}]";
    }

    // public function helperVersion(): Attribute
    // {
    //     return Attribute::make(
    //         get: function ($value) {
    //             if (isDev()) {
    //                 return 'latest';
    //             }

    //             return $value;
    //         }
    //     );
    // }

    /** Digits only, ready for a wa.me link; null when no number is set. */
    public function whatsappSupportNumber(): ?string
    {
        return preg_replace('/\D+/', '', (string) $this->whatsapp_support_number) ?: null;
    }
}
