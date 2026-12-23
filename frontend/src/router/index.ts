import { createRouter, createWebHistory } from 'vue-router'
import { useAdminAuthStore } from '@/stores/adminAuth'
import { useTenantAuthStore } from '@/stores/tenantAuth'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  // La página pública navega por anclas (#beneficios, #precio…) y baja con suavidad; el resto de
  // la app vuelve arriba en cada cambio de pantalla.
  scrollBehavior(to, _from, guardada) {
    if (guardada) return guardada
    if (to.hash) return { el: to.hash, behavior: 'smooth', top: 72 }
    return { top: 0 }
  },
  routes: [
    {
      // Página pública de vlyyt.mx: lo que hace el sistema, el precio y el contacto.
      path: '/',
      name: 'landing',
      component: () => import('../views/landing/LandingView.vue'),
    },
    {
      // spec 051: "Quiero una prueba". Va antes de `/:slug`; `prueba` es slug reservado.
      path: '/prueba',
      name: 'prueba',
      component: () => import('../views/prueba/PruebaView.vue'),
    },
    {
      path: '/admin/login',
      name: 'admin-login',
      component: () => import('../views/admin/LoginView.vue'),
    },
    {
      path: '/admin/forgot-password',
      name: 'admin-forgot-password',
      component: () => import('../views/admin/ForgotPasswordView.vue'),
    },
    {
      path: '/admin/reset-password/:token',
      name: 'admin-reset-password',
      component: () => import('../views/admin/ResetPasswordView.vue'),
    },
    {
      path: '/admin',
      name: 'admin-dashboard',
      component: () => import('../views/admin/DashboardView.vue'),
      meta: { requiresAdminAuth: true },
    },
    {
      path: '/admin/tenants',
      name: 'admin-tenants-lista',
      component: () => import('../views/admin/tenants/ListaTenantsView.vue'),
      meta: { requiresAdminAuth: true },
    },
    {
      path: '/admin/tenants/crear',
      name: 'admin-tenants-crear',
      component: () => import('../views/admin/tenants/CrearTenantView.vue'),
      meta: { requiresAdminAuth: true },
    },
    {
      path: '/admin/tenants/:id',
      name: 'admin-tenants-detalle',
      component: () => import('../views/admin/tenants/DetalleTenantView.vue'),
      meta: { requiresAdminAuth: true },
    },
    {
      path: '/admin/tenants/:id/editar',
      name: 'admin-tenants-editar',
      component: () => import('../views/admin/tenants/EditarTenantView.vue'),
      meta: { requiresAdminAuth: true },
    },
    {
      path: '/admin/paquetes',
      name: 'admin-paquetes-lista',
      component: () => import('../views/admin/paquetes/ListaPaquetesView.vue'),
      meta: { requiresAdminAuth: true },
    },
    {
      path: '/admin/paquetes/crear',
      name: 'admin-paquetes-crear',
      component: () => import('../views/admin/paquetes/CrearPaqueteView.vue'),
      meta: { requiresAdminAuth: true },
    },
    {
      path: '/admin/paquetes/:id/editar',
      name: 'admin-paquetes-editar',
      component: () => import('../views/admin/paquetes/EditarPaqueteView.vue'),
      meta: { requiresAdminAuth: true },
    },
    ...(import.meta.env.DEV
      ? [
          {
            path: '/admin/style-guide',
            name: 'admin-style-guide',
            component: () => import('../views/admin/StyleGuideView.vue'),
          },
        ]
      : []),
    {
      // spec tenant/001 (enmienda "el slug va inmediatamente después del dominio", RN-S2): la raíz
      // del tenant es su única entrada. Sin sesión pinta el login aquí mismo; con sesión, el
      // `beforeEach` la manda al Panel. Conserva el nombre `tenant-login` para que todo lo que ya
      // "manda al login" por nombre siga funcionando sin tocarlo.
      path: '/:slug',
      name: 'tenant-login',
      component: () => import('../views/tenant/LoginView.vue'),
    },
    {
      // Compatibilidad con los correos ya enviados (RN-S3/RN-S4): `/t/{slug}/login` cae aquí
      // después de la redirección de abajo, y `/{slug}/login` a secas también.
      path: '/:slug/login',
      redirect: (to) => ({ name: 'tenant-login', params: { slug: to.params.slug } }),
    },
    {
      // Las URLs viejas `/t/{slug}[/...]` siguen funcionando: se les quita el `/t/` y se conserva
      // el resto de la ruta (RN-S4). Se queda indefinidamente; los marcadores y correos no caducan.
      path: '/t/:slug/:resto(.*)*',
      redirect: (to) => {
        const resto = to.params.resto
        const cola = Array.isArray(resto) ? resto.join('/') : (resto ?? '')
        return `/${to.params.slug as string}${cola ? `/${cola}` : ''}`
      },
    },
    {
      path: '/:slug/forgot-password',
      name: 'tenant-forgot-password',
      component: () => import('../views/tenant/ForgotPasswordView.vue'),
    },
    {
      path: '/:slug/reset-password/:token',
      name: 'tenant-reset-password',
      component: () => import('../views/tenant/ResetPasswordView.vue'),
    },
    {
      path: '/:slug/panel',
      name: 'tenant-panel',
      component: () => import('../views/tenant/panel/PanelView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/usuarios',
      name: 'tenant-usuarios-lista',
      component: () => import('../views/tenant/usuarios/ListaUsuariosView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/usuarios/crear',
      name: 'tenant-usuarios-crear',
      component: () => import('../views/tenant/usuarios/CrearUsuarioView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/usuarios/:id/editar',
      name: 'tenant-usuarios-editar',
      component: () => import('../views/tenant/usuarios/EditarUsuarioView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/despachadores',
      name: 'tenant-despachadores-lista',
      component: () => import('../views/tenant/despachadores/ListaDespachadoresView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/conductores',
      name: 'tenant-conductores-lista',
      component: () => import('../views/tenant/conductores/ListaConductoresView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/conductores/crear',
      name: 'tenant-conductores-crear',
      component: () => import('../views/tenant/conductores/CrearConductorView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/conductores/:id/editar',
      name: 'tenant-conductores-editar',
      component: () => import('../views/tenant/conductores/EditarConductorView.vue'),
      meta: { requiresTenantAuth: true },
    },
    // spec tenant/047, D-37: la pantalla de Conversaciones se borró; el chat "WhatsApp IA" la
    // sustituye. Un enlace guardado lleva al Panel, donde el chat arranca abierto.
    {
      path: '/:slug/panel/conversaciones',
      redirect: (to) => ({ name: 'tenant-panel', params: { slug: to.params.slug } }),
    },
    {
      path: '/:slug/panel/clientes',
      name: 'tenant-clientes-lista',
      component: () => import('../views/tenant/clientes/ListaClientesView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/clientes/crear',
      name: 'tenant-clientes-crear',
      component: () => import('../views/tenant/clientes/CrearClienteView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/clientes/:id/editar',
      name: 'tenant-clientes-editar',
      component: () => import('../views/tenant/clientes/EditarClienteView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/clientes/:id/direcciones',
      name: 'tenant-direcciones-lista',
      component: () =>
        import('../views/tenant/clientes/direcciones/ListaDireccionesClienteView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/clientes/:id/direcciones/crear',
      name: 'tenant-direcciones-crear',
      component: () => import('../views/tenant/clientes/direcciones/CrearDireccionClienteView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/clientes/:id/direcciones/:direccionId/editar',
      name: 'tenant-direcciones-editar',
      component: () =>
        import('../views/tenant/clientes/direcciones/EditarDireccionClienteView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/solicitudes-registro',
      name: 'tenant-solicitudes-registro',
      component: () => import('../views/tenant/solicitudes/SolicitudesRegistroView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/configuracion',
      name: 'tenant-configuracion',
      component: () => import('../views/tenant/configuracion/ConfiguracionView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/reportes/pagos-conductores',
      name: 'tenant-reporte-pagos-conductores',
      component: () => import('../views/tenant/reportes/PagosConductoresView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/comisiones',
      name: 'tenant-comisiones',
      component: () => import('../views/tenant/comisiones/ComisionesView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      // spec tenant/044: promociones de envío gratis, solo AdminCliente y con la flotilla habilitada.
      path: '/:slug/panel/promociones/:id?',
      name: 'tenant-promociones',
      component: () => import('../views/tenant/promociones/PromocionesView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      // spec tenant/046, RN-32: pendientes por cambios de ruta (AdminCliente y Despachador).
      path: '/:slug/panel/cambios-de-ruta',
      name: 'tenant-cambios-de-ruta',
      component: () => import('../views/tenant/cambiosDeRuta/PendientesCambioRutaView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      // spec tenant/050 §5.8, E5-05: avisos del agente por eventos (AdminCliente y Despachador).
      path: '/:slug/panel/avisos-agente',
      name: 'tenant-avisos-agente',
      component: () => import('../views/tenant/avisosAgente/AvisosAgenteView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      // spec tenant/038: una sola ruta con el número opcional, para que el menú la marque activa
      // también con un video abierto (`/tutoriales/04`).
      path: '/:slug/panel/tutoriales/:numero?',
      name: 'tenant-tutoriales',
      component: () => import('../views/tenant/tutoriales/TutorialesView.vue'),
      meta: { requiresTenantAuth: true },
    },
    {
      path: '/:slug/panel/cambiar-password',
      name: 'tenant-cambiar-password',
      component: () => import('../views/tenant/cuenta/CambiarPasswordView.vue'),
      meta: { requiresTenantAuth: true },
    },
  ],
})

router.beforeEach(async (to) => {
  if (to.meta.requiresAdminAuth) {
    const auth = useAdminAuthStore()
    if (!auth.checked) {
      await auth.fetchMe()
    }

    if (!auth.isAuthenticated) {
      return { name: 'admin-login' }
    }
  }

  // spec tenant/001 (enmienda "el slug va inmediatamente después del dominio", RN-S2): la raíz del
  // tenant decide sola. Se resuelve la sesión antes de dejar pintar nada, así quien ya la tiene
  // nunca ve el formulario "un instante" (RN-S8); el guard de `tenant-panel` decide después si es
  // operativo o va a Clientes (spec 007, RN-A1). Antes esto era una redirección `/t/:slug` → Panel.
  if (to.name === 'tenant-login') {
    const slug = to.params.slug as string
    const auth = useTenantAuthStore()
    if (!auth.checked || auth.slug !== slug) {
      await auth.fetchMe(slug)
    }

    if (auth.isAuthenticated) {
      return { name: 'tenant-panel', params: { slug } }
    }
  }

  if (to.meta.requiresTenantAuth) {
    const slug = to.params.slug as string
    const auth = useTenantAuthStore()
    if (!auth.checked || auth.slug !== slug) {
      await auth.fetchMe(slug)
    }

    if (!auth.isAuthenticated) {
      // spec tenant/038 (D7): el login regresa aquí después de iniciar sesión.
      return { name: 'tenant-login', params: { slug }, query: { redirect: to.fullPath } }
    }

    // El "operativo" (quien ve el Panel) depende de la configuración del tenant, no solo del rol:
    // Despachador cuando usa despachadores, AdminCliente cuando no (spec tenant/011). La regla vive
    // en el store, compartida con el login y el layout (spec tenant/007, RN-A1). Un rol que no es
    // ninguno de los dos tampoco es operativo, así que la comprobación de rol de antes sobra.
    const usaDespachadores = auth.usuario?.usar_despachadores === 'Sí'

    if (to.name === 'tenant-panel' && !auth.esOperativo) {
      return { name: 'tenant-clientes-lista', params: { slug } }
    }

    if (to.name === 'tenant-despachadores-lista' && !usaDespachadores) {
      return { name: 'tenant-clientes-lista', params: { slug } }
    }

    if (
      (to.name === 'tenant-configuracion' ||
        to.name === 'tenant-reporte-pagos-conductores' ||
        to.name === 'tenant-comisiones' ||
        to.name === 'tenant-promociones') &&
      auth.usuario?.rol !== 'AdminCliente'
    ) {
      return { name: 'tenant-clientes-lista', params: { slug } }
    }
  }

  return true
})

export default router
