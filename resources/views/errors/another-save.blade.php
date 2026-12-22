{{--
    A save that could not take its turn (Keep 0.6): the database stopped it because of
    another save at the same moment. Sent with status 409 by bootstrap/app.php, for the
    errors App\Support\TurnMissed names and no other.
      message  what happened and what to do; a JSON request gets the same words
--}}
@extends('errors.minimal')

@section('code', '409')
@section('title', 'Not saved')
@section('message', $message)
