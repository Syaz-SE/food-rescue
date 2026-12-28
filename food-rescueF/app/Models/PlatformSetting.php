<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformSetting extends Model
{
    protected $table = 'platform_settings';
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'updated_by'];

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $row = static::find($key);

        return $row ? $row->value : $default;
    }

    public static function setValue(string $key, mixed $value, ?int $actorId = null): void
    {
        static::updateOrCreate(
            ['key' => $key],
            ['value' => (string) $value, 'updated_by' => $actorId]
        );
    }

    public static function urgentMatchingConfig(): array
    {
        return [
            'urgent_auto_approve_enabled' => filter_var(static::getValue('urgent_auto_approve_enabled', '0'), FILTER_VALIDATE_BOOLEAN),
            'urgent_expiry_threshold_hours' => max(1, (int) static::getValue('urgent_expiry_threshold_hours', '6')),
            'urgent_admin_wait_minutes' => max(5, (int) static::getValue('urgent_admin_wait_minutes', '30')),
            'volunteer_acceptance_deadline_minutes' => max(5, (int) static::getValue('volunteer_acceptance_deadline_minutes', (string) config('notifications.volunteer_acceptance_deadline_minutes', 15))),
            'dual_confirmation_timeout_minutes' => max(5, (int) static::getValue('dual_confirmation_timeout_minutes', (string) config('notifications.dual_confirmation_delay_minutes', 30))),
            'normal_request_reminder_minutes' => max(10, (int) static::getValue('normal_request_reminder_minutes', '60')),
            'volunteer_max_active_tasks' => max(1, (int) static::getValue('volunteer_max_active_tasks', '3')),
        ];
    }
}
