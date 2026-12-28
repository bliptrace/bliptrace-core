<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Alerting\DeviceAlerter;
use Bliptrace\Core\Enums\DeviceStatus;
use Bliptrace\Core\Models\Device;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Move devices between statuses and alert once per project and direction, so a site that
 * loses power is one message. Devices behind a silent gateway become Unknown, without an alert.
 */
class CheckDevices
{
    public function __construct(private readonly DeviceAlerter $alerter) {}

    /** @return int how many devices changed status */
    public function __invoke(): int
    {
        $now = now();
        $changed = 0;
        $alerts = [];

        Device::query()
            ->where(fn ($q) => $q
                ->where('status', '!=', DeviceStatus::Online->value)
                ->orWhere('app_due_at', '<', $now)
                ->orWhere('device_due_at', '<', $now)
                ->orWhereNotNull('offline_at'))
            ->chunkById(500, function (Collection $devices) use ($now, &$changed, &$alerts): void {
                $gateways = $this->gateways($devices);

                foreach ($devices as $device) {
                    $was = $device->status;
                    $next = $this->next($device, $gateways["{$device->project_id}:{$device->via}"] ?? null, $now);

                    if ($next === $was || ! $this->save($device, $next, $now)) {
                        continue;
                    }

                    $changed++;
                    if ($next->isFault() && ! $was->isFault()) {
                        $alerts[$device->project_id][DeviceAlerter::SILENT][] = $device;
                    } elseif ($next === DeviceStatus::Online && $was->isFault()) {
                        $alerts[$device->project_id][DeviceAlerter::RECOVERED][] = $device;
                    }
                }
            });

        foreach ($alerts as $projectId => $events) {
            foreach ($events as $event => $devices) {
                $this->alerter->send($projectId, $event, $devices);
            }
        }

        return $changed;
    }

    private function next(Device $device, ?Device $gateway, CarbonInterface $now): DeviceStatus
    {
        $status = $device->signalStatus($now);

        // A device already known to be down stays down: its outage has been announced.
        if ($status !== DeviceStatus::Offline || $gateway === null || $device->status === DeviceStatus::Offline) {
            return $status;
        }

        if ($gateway->signalStatus($now) === DeviceStatus::Offline) {
            return DeviceStatus::Unknown;
        }

        // The gateway is back: give its devices one normal silence before judging them.
        $settling = $device->status === DeviceStatus::Unknown
            && ($gateway->status !== DeviceStatus::Online
                || $gateway->status_since->copy()->addSeconds($device->toleranceSeconds())->gte($now));

        return $settling ? DeviceStatus::Unknown : $status;
    }

    /** Saves only if no check-in arrived since the row was read, so a late one never causes an alert. */
    private function save(Device $device, DeviceStatus $next, CarbonInterface $now): bool
    {
        $updated = Device::query()
            ->whereKey($device->getKey())
            ->where('app_due_at', $device->getRawOriginal('app_due_at'))
            ->where('device_due_at', $device->getRawOriginal('device_due_at'))
            ->where('offline_at', $device->getRawOriginal('offline_at'))
            ->update(['status' => $next, 'status_since' => $now]);

        if ($updated === 0) {
            return false;
        }

        $device->status = $next;
        $device->status_since = $now;

        return true;
    }

    /**
     * @param  Collection<int, Device>  $devices
     * @return array<string, Device>
     */
    private function gateways(Collection $devices): array
    {
        $behind = $devices->where('via', '!=', '');

        return $behind->isEmpty() ? [] : Device::query()
            ->whereIn('project_id', $behind->pluck('project_id')->unique())
            ->whereIn('external_id', $behind->pluck('via')->unique())
            ->get()
            ->keyBy(fn (Device $d): string => "{$d->project_id}:{$d->external_id}")
            ->all();
    }
}
