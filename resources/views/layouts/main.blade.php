<!DOCTYPE html>
<html lang="de">
<head>
    <title>Senex-Logistics</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="https://maxcdn.bootstrapcdn.com/bootstrap/3.4.1/css/bootstrap.min.css">
    <script src="https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
    <script src="https://maxcdn.bootstrapcdn.com/bootstrap/3.4.1/js/bootstrap.min.js"></script>
    <link href="{{ asset('/css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}" rel="stylesheet">
</head>
 
<body>
 
<nav class="navbar navbar-inverse navbar-fixed-top">
    <div class="container">
        <div class="navbar-header">
            <button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target="#navbar" aria-expanded="false" aria-controls="navbar">
                <span class="sr-only">Toggle navigation</span>
                <span class="icon-bar"></span>
                <span class="icon-bar"></span>
                <span class="icon-bar"></span>
            </button>
            <a class="navbar-brand" href="/index.php">STRERATH-Transporte</a>
        </div>
        <div id="navbar" class="collapse navbar-collapse">
            <ul class="nav navbar-nav">
                <li class="dropdown">
                  <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">Auftragsabwicklung <span class="caret"></span></a>
                  <ul class="dropdown-menu">
                    <li><a href="/mission/calendar">Kalender</a></li>
                    <li><a href="/mission/new">Auftrag anlegen</a></li>
                    <li><a href="/mission/view">Auftrags-Übersicht</a></li>
                    <li><a href="/mission/viewNoDriver">Fahrer zuweisen</a></li>
                    <li><a href="/mission/viewNoDeliveryNote">Lieferschein eingeben</a></li>
                  </ul>
                </li>
                <li><a href="/menu_invoice">Rechnungswesen</a></li>
                <li class="dropdown">
                  <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">Konfiguration<span class="caret"></span></a>
                  <ul class="dropdown-menu">
                    <li><a href='/drivers'" >Fahrer verwalten</a></li>
                    <li><a href='/customer'" >Kunden verwalten</a></li>
                  </ul>
                </li>
                <li class="dropdown">
                  <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">Auswertung<span class="caret"></span></a>
                  <ul class="dropdown-menu">
                    <li><a href='/chart'" >Zeitraum wählen</a></li>
                    <li><a href='/chart/1'" >Strerath Transporte</a></li>
                    <li><a href='/chart/2'" >Sabine Heinrichs Transporte</a></li>
                  </ul>
                </li>
            </ul>
        </div><!--/.nav-collapse -->
    </div>
</nav>
 
<div class="container background">
 <br>
@if (session('einvoice_warnings'))
    <div class="redbox" style="width: 95%; clear: both; padding: 10px">
        <h3>Hinweis E-Rechnung</h3>
        <ul>
            @foreach (session('einvoice_warnings') as $warning)
                <li>{{ $warning }}</li>
            @endforeach
        </ul>
        Bitte die fehlenden Daten (Kunde bzw. Fahrer) ergänzen und das Dokument neu erzeugen.
    </div>
@endif
    @yield('content')
 
</div><!-- /.container -->
 
<script src="{{ asset('/js/mobile-tables.js') }}?v={{ filemtime(public_path('js/mobile-tables.js')) }}"></script>
</body>
</html>