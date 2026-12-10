    <aside class="sidebar" id="sidebar">

        <div class="brand">
            <div class="brand-logo">
                <img src="{{ asset('images/logo-tp.png') }}"
                     alt="Logotipo TP Enfermería">
            </div>

            <span>Ficha Clínica TP</span>
        </div>

        <div class="nav-title">PRINCIPAL</div>

        <a href="{{ route('preview.estudiante.casos') }}"
           class="nav-link{{ request()->routeIs('preview.estudiante.casos', 'estudiante.dashboard', 'estudiante.mis-casos') ? ' active' : '' }}">
            Mis casos clínicos
        </a>

        <div class="nav-title">CUENTA</div>
        @include('shared.notifications-link')


        <form action="{{ route('delivery.logout') }}" method="POST">@csrf<button type="submit" class="nav-link" style="width:100%;border:0;background:transparent;text-align:left;cursor:pointer">Cerrar sesión</button></form>

    </aside>
