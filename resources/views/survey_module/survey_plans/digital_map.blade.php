@extends('survey_module.layouts.klaes')

@php
  // Geo-informatics > Digital Map (CR 201102026 item 1h): the Digital Plotting map as a tool on its own. Plot beacons by
  // X / Y or by bearing and distance, digitize, measure, add Map Graphics and export. Nothing here is saved or sent.
  $PageTitle = 'Digital Map';
  $PageDescription = 'The Digital Plotting map as a tool: plot, digitize, measure, add map graphics and export. Nothing is saved.';
@endphp

@section('page-title', $PageTitle . ' — KLAES')

@section('survey-content')
<div style="background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:20px 22px;display:grid;gap:18px;">
  @include('survey_module.survey_plans._plan_check', ['spcMode' => 'digital', 'spcSearchUrl' => route('survey-module.survey-plans.beacons'), 'spcPrefill' => null])
  @include('survey_module.survey_plans._plan_check_export', ['spcExportNo' => 4])
</div>
@endsection
