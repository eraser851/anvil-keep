{{--
    A month outside the ones Keep shows (Keep 0.3, plan decision W5): from the month of
    the first transaction to 24 months ahead. Sent with status 404 by App\Support\MonthRange.
      month  what was asked for
      from   the first month, "March 2026"
      to     the last month, "November 2028"
--}}
@extends('errors.minimal')

@section('code', '404')
@section('title', 'No such month')
@section('message', 'Keep shows the months from '.$from.' to '.$to.': from your first transaction to two years ahead.')
