<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Notificaciones - Ficha Clínica TP</title>
    @php
        $user = auth()->user();
        $admin = $user->hasRole('administrador');
        $staff = $admin || $user->hasRole('docente');
        $panel = $admin ? route('admin.dashboard') : ($staff ? route('preview.docente.dashboard') : route('preview.estudiante.casos'));
    @endphp
    @if($staff)
        <link rel="stylesheet" href="{{ asset('css/docente.css') }}">
        <link rel="stylesheet" href="{{ asset('css/nav-compartido.css') }}">
        <link rel="stylesheet" href="{{ asset('css/docente-ajustes.css') }}">
    @else
        <link rel="stylesheet" href="{{ asset('css/estudiante-casos.css') }}">
    @endif
    <style>
        .notification-list{max-width:880px;margin:0 auto;width:100%;overflow-wrap:anywhere}
        .notification-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px}
        .notification-heading h1{margin:0;color:#103f69;font-size:28px}
        .notification-entry{background:#fff;border:1px solid #d4dfe8;border-radius:12px;padding:18px;margin-bottom:12px}
        .notification-entry.new{border-left:5px solid #2872b6}
        .notification-entry .date{font-size:12px;color:#53657c}
        .notification-action{display:inline-block;background:#1c5c93;color:#fff;border:0;border-radius:6px;padding:10px 15px;cursor:pointer;text-decoration:none;font:inherit}
        .notification-action:hover{background:#064778}
        .notification-pages{margin:20px 0;overflow-wrap:anywhere}
        .notification-pages svg{width:20px;height:20px}
        .topbar .user-info{min-width:0}
        .topbar .user-details{min-width:0;overflow-wrap:anywhere}
        @media(max-width:700px){.notification-heading h1{font-size:24px}.notification-entry{padding:14px}}
    </style>
</head>
<body>
<div class="app" id="app">
    @if($staff)
        @include('shared.navigation')
    @else
        @include('estudiante.partials.sidebar-casos')
    @endif
    <div class="main">
        <header class="topbar">
            <div class="topbar-left">
                <button type="button" class="menu-toggle" id="menuToggle" aria-label="Ocultar menú lateral" aria-controls="sidebar" aria-expanded="true"><span></span><span></span><span></span></button>
                <strong>Notificaciones</strong>
            </div>
            <div class="user-info">
                <div class="user-details"><strong>{{ $user->name }}</strong><small>{{ $admin ? 'Panel administrativo' : ($staff ? 'Panel docente' : (\App\Support\ThirdYear::isThirdYear($user) ? '3.º medio' : '4.º medio')) }}</small></div>
                <div class="{{ $staff ? 'avatar' : 'user-avatar' }}">{{ $admin ? 'A' : ($staff ? 'D' : 'E') }}</div>
            </div>
        </header>
        <main class="content">
            <section class="notification-list">
                <div class="notification-heading"><h1>Notificaciones</h1><a class="notification-action" href="{{ $panel }}">Volver al panel</a></div>
                <p>Recibirás avisos cuando se asignen casos, se entreguen fichas o se publiquen evaluaciones, según tu rol.</p>
                @forelse($notices as $notice)
                    <article class="notification-entry {{ $notice->read_at ? '' : 'new' }}">
                        <strong>{{ $notice->data['titulo'] ?? 'Notificación' }}</strong>
                        <p>{{ $notice->data['mensaje'] ?? '' }}</p>
                        <p class="date">{{ $notice->created_at->format('d/m/Y H:i') }} · {{ $notice->read_at ? 'Leída' : 'Sin leer' }}</p>
                        <form method="POST" action="{{ route('notifications.read',$notice->id) }}">@csrf<button type="submit" class="notification-action">{{ $notice->read_at ? 'Abrir' : 'Marcar como leída y abrir' }}</button></form>
                    </article>
                @empty
                    <div class="notification-entry">No tienes notificaciones por el momento.</div>
                @endforelse
                <div class="notification-pages">{{ $notices->links() }}</div>
            </section>
        </main>
    </div>
</div>
<script src="{{ asset('js/sidebar-compartida.js') }}" defer></script>
@include('shared.app-extras')
</body>
</html>
