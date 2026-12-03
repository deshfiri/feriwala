<?php

namespace App\Domain\Risk\Enums;

/**
 * Every check fraud protection can make (D47), and how each starts out.
 *
 * Three kinds: a check that **refuses** the order before it is taken, one that
 * **adds** to its risk score, and one that **takes away** from it. Staff switch
 * each on or off and set its limit, its time window and its points.
 */
enum RiskRule: string
{
    // Refuses the order.
    case DuplicateOrder = 'duplicate_order';
    case MobileRate = 'mobile_rate';
    case DeviceRate = 'device_rate';
    case IpRate = 'ip_rate';

    // Adds to the score.
    case FailedDeliveries = 'failed_deliveries';
    case OpenOrders = 'open_orders';
    case SharedDevice = 'shared_device';
    case SharedIp = 'shared_ip';
    case ManyDistricts = 'many_districts';
    case HighValue = 'high_value';
    case HighQuantity = 'high_quantity';
    case NotVerified = 'not_verified';
    case FakeName = 'fake_name';
    case ShortAddress = 'short_address';
    case CourierSuccess = 'courier_success';
    case CourierReports = 'courier_reports';

    // Takes away from the score.
    case CodeVerified = 'code_verified';
    case PastDelivered = 'past_delivered';

    public const REFUSE = 'refuse';

    public const ADD = 'add';

    public const REDUCE = 'reduce';

    public function kind(): string
    {
        return match ($this) {
            self::DuplicateOrder, self::MobileRate, self::DeviceRate, self::IpRate => self::REFUSE,
            self::CodeVerified, self::PastDelivered => self::REDUCE,
            default => self::ADD,
        };
    }

    /**
     * How the rule starts out. `limit` and `window` are left out where the rule
     * has none; `points` where it refuses rather than scores.
     *
     * @return array{limit?: int, window?: int, points?: int}
     */
    public function defaults(): array
    {
        return match ($this) {
            self::DuplicateOrder => ['window' => 10],
            self::MobileRate => ['limit' => 5, 'window' => 24],
            self::DeviceRate => ['limit' => 5, 'window' => 24],
            // Phone companies here put many customers behind one address, so
            // this one is generous.
            self::IpRate => ['limit' => 20, 'window' => 1],
            self::FailedDeliveries => ['limit' => 2, 'points' => 35],
            self::OpenOrders => ['limit' => 3, 'points' => 15],
            self::SharedDevice => ['limit' => 3, 'window' => 168, 'points' => 25],
            self::SharedIp => ['limit' => 6, 'window' => 24, 'points' => 10],
            self::ManyDistricts => ['limit' => 3, 'window' => 720, 'points' => 15],
            self::HighValue => ['limit' => 5000, 'points' => 15],
            self::HighQuantity => ['limit' => 10, 'points' => 10],
            self::NotVerified => ['points' => 5],
            self::FakeName => ['points' => 20],
            self::ShortAddress => ['limit' => 10, 'points' => 15],
            self::CourierSuccess => ['limit' => 60, 'points' => 40],
            self::CourierReports => ['limit' => 1, 'points' => 35],
            self::CodeVerified => ['points' => 15],
            self::PastDelivered => ['limit' => 2, 'points' => 25],
        };
    }

    /** What the limit counts: orders, numbers, taka, pieces, letters, a percentage… */
    public function limitUnit(): ?string
    {
        return match ($this) {
            self::MobileRate, self::DeviceRate, self::IpRate, self::OpenOrders,
            self::FailedDeliveries, self::PastDelivered => 'orders',
            self::SharedDevice, self::SharedIp => 'numbers',
            self::ManyDistricts => 'districts',
            self::HighValue => 'taka',
            self::HighQuantity => 'pieces',
            self::ShortAddress => 'letters',
            self::CourierSuccess => 'percent',
            self::CourierReports => 'reports',
            default => null,
        };
    }

    public function windowUnit(): ?string
    {
        return match ($this) {
            self::DuplicateOrder => 'minutes',
            self::MobileRate, self::DeviceRate, self::IpRate,
            self::SharedDevice, self::SharedIp, self::ManyDistricts => 'hours',
            default => null,
        };
    }

    public function maxLimit(): int
    {
        return match ($this) {
            self::HighValue => 10_000_000,
            self::CourierSuccess => 100,
            default => 1000,
        };
    }

    /**
     * Where what it found comes from. A Partner is told of their own order and
     * of the couriers' figures; what was seen across Banij they are told only
     * as a fact, never whose orders or how many.
     */
    public function isPlatformWide(): bool
    {
        return in_array($this, [
            self::FailedDeliveries, self::OpenOrders, self::SharedDevice,
            self::SharedIp, self::ManyDistricts, self::PastDelivered, self::HighValue,
        ], true);
    }

    public function label(): string
    {
        return __('fraud.rules.'.$this->value.'.label');
    }
}
