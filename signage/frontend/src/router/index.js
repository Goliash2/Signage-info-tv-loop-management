import { createRouter, createWebHistory } from 'vue-router'
import Kiosk from '../views/Kiosk.vue'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    // /tv/ - the screen flagged as default on the server. This is also what a
    // kiosk installed before screens existed is still pointed at.
    {
      path: '/',
      name: 'default-screen',
      component: Kiosk,
    },
    // /tv/<slug> - one named screen. 'kiosk' is reserved and resolves to the
    // default screen too, because that is the path the original installation
    // redirected to.
    {
      path: '/:slug',
      name: 'screen',
      component: Kiosk,
      props: true,
    },
  ],
})

export default router
