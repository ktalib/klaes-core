@extends('survey_module.layouts.klaes')

@php
  // Geo-informatics > Digital Map (CR 201102026 item 1h): the Digital Plotting map as a tool on its own. Plot beacons by
  // X / Y or by bearing and distance, digitize, measure, add Map Graphics and export. Nothing here is saved or sent.
  $PageTitle = 'Digital Map';
  $PageDescription = 'The Digital Plotting map as a tool: plot, digitize, measure, add map graphics and export. Nothing is saved.';
  // Opened from a department's sidebar (2026-11-29): named for it, and what is drawn there is saved in its layers.
  [$PageTitle, $PageDescription] = match (request('url')) {
      'pp' => ['Digital Map · Physical Planning', 'Draw the site plan (sketch) on the map: its sides and area show, then its details. Saved in the Site Plan (Sketch) layer.'],
      'kamma' => ['Digital Map · KAMMA', 'Draw the site plan (sketch) on the map: its sides and area show, then its details. Saved in the Site Plan (Sketch) layer.'],
      'kadca' => ['Digital Map · KADCA', 'Place the building site plan, then draw each building inside its plot: it takes the Plot ID. Saved in your Building layers.'],
      // Department GIS maps (Change Request 02122026 item 9): each in its own dataset of the KLAES geodatabase.
      'sltr' => ['Digital Map · SLTR', 'Draw the plots on the map: their sides and area show, then their details. Saved in the SLTR dataset.'],
      'st' => ['Digital Map · Sectional Titling', 'Draw the schemes, the sections, the units (their corners and sides are made for you) and the shared / common areas. Saved in the ST dataset.'],
      // KANGIS › GIS, and GIS › GIS on its own (2026-12-04).
      'kangis' => ['Digital Map · KANGIS', 'Draw the plots on the map: their sides and area show, then their details. Saved in the KANGIS dataset.'],
      'gis' => ['GIS Interface', 'Draw the plots on the map: their sides and area show, then their details. Saved in the GIS dataset.'],
      // Special Assignment › GIS (user, 2026-12-04): the plots, coloured by land use.
      'sp' => ['GIS · Special Assignment', 'The plots, coloured by land use. Zoom in to see them.'],
      default => [$PageTitle, $PageDescription],
  };
@endphp

@section('page-title', $PageTitle . ' — KLAES')

@section('survey-content')
<div style="background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:20px 22px;display:grid;gap:18px;">
  {{-- From the Physical Planning sidebar (?url=pp, 2026-11-29): Create Feature makes a Charting layer (Physical Planning).
       From the KADCA sidebar (?url=kadca): a Building layer (KADCA). The page reads ?url itself (_plan_check, data-fl-area). --}}
  @include('survey_module.survey_plans._plan_check', ['spcMode' => 'digital', 'spcSearchUrl' => route('survey-module.survey-plans.beacons'), 'spcPrefill' => null, 'spcPp' => request('url') === 'pp'])
  @include('survey_module.survey_plans._plan_check_export', ['spcExportNo' => 4])
</div>
@endsection
