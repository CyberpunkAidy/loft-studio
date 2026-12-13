<?php

namespace App\Support;

use RuntimeException;

/** Tickets that can't be had as asked (sold out, sales closed, too many at once). The message is for the buyer. */
class TicketException extends RuntimeException {}
