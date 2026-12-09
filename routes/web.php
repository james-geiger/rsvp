<?php

use App\Http\Controllers\EventCalendarController;
use App\Http\Controllers\ExportGuestListController;
use App\Http\Controllers\TwilioWebhookController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', 'events')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::redirect('dashboard', 'events')->name('dashboard');

    Route::livewire('events', 'pages::events.index')->name('events.index');
    Route::livewire('events/create', 'pages::events.form')->name('events.create');
    Route::livewire('events/{event}', 'pages::events.show')->name('events.show');
    Route::livewire('events/{event}/edit', 'pages::events.form')->name('events.edit');
    Route::get('events/{event}/guests.csv', ExportGuestListController::class)->name('events.export');

    Route::livewire('contacts', 'pages::contacts.index')->name('contacts.index');
});

// Guest-facing pages, reached by token.
Route::livewire('e/{event:public_token}', 'pages::rsvp.event')->name('rsvp.event');
Route::get('e/{event:public_token}/event.ics', [EventCalendarController::class, 'event'])->name('rsvp.calendar');
Route::livewire('i/{invitation:token}', 'pages::rsvp.invitation')->name('rsvp.invitation');
Route::post('webhooks/twilio', TwilioWebhookController::class)->name('webhooks.twilio');
Route::get('i/{invitation:token}/event.ics', [EventCalendarController::class, 'invitation'])->name('rsvp.invitation.calendar');

require __DIR__.'/settings.php';
