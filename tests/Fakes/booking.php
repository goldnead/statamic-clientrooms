<?php

namespace Goldnead\StatamicBooking\Models;

// Stand-in for the optional booking addon.
if (! class_exists(Booking::class)) {
    class Booking
    {
        public static function tableName(): string
        {
            return config('statamic-booking.table', 'bookings');
        }
    }
}
