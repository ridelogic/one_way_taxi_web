<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Services\Fleet\FleetBookingService;
use Illuminate\Console\Command;

/** Send website bookings that never reached the dispatcher's Manage Enquiry (enquiry_logs). */
class PushFleetEnquiries extends Command
{
    protected $signature = 'fleet:push-enquiries {--all : Include bookings whose travel date has passed} {--dry-run : List them without sending}';

    protected $description = 'Send website bookings that are not yet in the fleet admin Manage Enquiry';

    public function handle(FleetBookingService $service): int
    {
        if (! $service->enabled()) {
            $this->error('The fleet connection is off (FLEET_ENABLED / FLEET_PUSH_BOOKINGS) or FLEET_ADMIN_URL / FLEET_API_KEY is not set.');

            return self::FAILURE;
        }

        $bookings = Booking::with(['vehicleCategory', 'pickupCity'])
            ->whereNull('fleet_enquiry_id')
            ->whereNull('fleet_trip_id')
            ->when(! $this->option('all'), fn ($q) => $q->whereDate('travel_date', '>=', now()->toDateString()))
            ->orderBy('id')
            ->get();

        if ($bookings->isEmpty()) {
            $this->info('Nothing to send.');

            return self::SUCCESS;
        }

        $sent = 0;
        foreach ($bookings as $booking) {
            if ($this->option('dry-run')) {
                $this->line("{$booking->reference}  {$booking->trip_type->label()}  {$booking->travel_date->format('Y-m-d')}");

                continue;
            }
            $fleet = ($booking->fare_breakdown['source'] ?? null) === 'fleet' ? ($booking->fare_breakdown['fleet'] ?? null) : null;
            if ($service->pushWebsiteBooking($booking, $fleet, $fleet ? null : 'Sent later from the website — please confirm the fare.')) {
                $sent++;
                $this->line("{$booking->reference} → enquiry #{$booking->fresh()->fleet_enquiry_id}");
            } else {
                $this->warn("{$booking->reference} failed: {$booking->fresh()->fleet_sync_error}");
            }
        }

        $this->info($this->option('dry-run') ? "{$bookings->count()} booking(s) would be sent." : "{$sent} of {$bookings->count()} booking(s) sent to Manage Enquiry.");

        return self::SUCCESS;
    }
}
