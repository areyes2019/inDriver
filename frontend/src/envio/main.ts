import '../pide/pide.css'
import '@/lib/icons'

import { createApp } from 'vue'

import EnvioApp from './EnvioApp.vue'

// Seguimiento por enlace (spec tenant/043): sin router ni Pinia, para que abra rápido (D-11).
createApp(EnvioApp).mount('#envio')
