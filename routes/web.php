<?php

use App\Http\Controllers\ExportGuestListController;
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

require __DIR__.'/settings.php';
