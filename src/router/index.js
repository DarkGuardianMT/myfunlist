import { createRouter, createWebHistory } from 'vue-router'
import HomeView from '../views/HomeView.vue'
import DiscoverView from '../views/DiscoverView.vue'
import LibraryView from '../views/LibraryView.vue'
import ProfileView from '../views/ProfileView.vue'
import ListsView from '../views/ListsView.vue'
import ListDetailView from '../views/ListDetailView.vue'
import LoginView from '../views/LoginView.vue'
import RegisterView from '../views/RegisterView.vue'
import MediaDetailView from '../views/MediaDetailView.vue'
import { browsingScrollBehavior, rememberBrowsingPosition, rememberDetailOrigin } from './browsingContext.js'
import { openLibraryDiscoverEnabled } from '../domain/bookProviders.js'
import { accountRecoveryEnabled } from '../services/accountRecovery.js'

const tierListSection = { render: () => null }
const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  scrollBehavior: browsingScrollBehavior,
  routes: [
    { path: '/', component: HomeView },
    { path: '/discover', name: 'discover', component: DiscoverView, meta: { openLibraryEnabled: openLibraryDiscoverEnabled },
      props: route => ({ openLibraryEnabled: route.meta.openLibraryEnabled }) },
    { path: '/community', name: 'community', component: () => import('../views/CommunityView.vue') },
    { path: '/media/:mediaType/:source/:sourceId', name: 'media-detail', component: MediaDetailView },
    { path: '/library', component: LibraryView },
    { path: '/lists', name: 'lists', component: ListsView, meta: { listsSection: true } },
    { path: '/lists/:id', component: ListDetailView, meta: { listsSection: true } },
    { path: '/shared/:kind(lists|tier-lists)', name: 'shared-list', component: () => import('../views/SharedListView.vue') },
    { path: '/u/:username', name: 'public-profile', component: () => import('../views/PublicProfileView.vue') },
    ...(import.meta.env && import.meta.env.VITE_TIER_LISTS_ENABLED === 'true' ? [{
      path: '/tier-lists', component: () => import('../views/TierListsView.vue'), meta: { listsSection: true },
      children: [
        { path: '', name: 'tier-lists', component: tierListSection },
        { path: 'new', name: 'tier-lists-create', component: tierListSection },
        { path: ':id', name: 'tier-lists-board', component: tierListSection },
      ],
    }] : [{ path: '/tier-lists/:id?', redirect: '/lists' }]),
    { path: '/profile', component: ProfileView },
    { path: '/login', component: LoginView },
    { path: '/register', component: RegisterView },
    { path: '/complete-signup', component: () => import('../views/CompleteSignupView.vue') },
    ...(accountRecoveryEnabled ? [
      { path: '/forgot-password', component: () => import('../views/ForgotPasswordView.vue') },
      { path: '/reset-password', component: () => import('../views/ResetPasswordView.vue') },
      { path: '/verify-email', component: () => import('../views/VerifyEmailView.vue') },
    ] : []),
  ],
})

router.beforeEach((to, from) => {
  rememberBrowsingPosition(from, { left: window.scrollX, top: window.scrollY })
  rememberDetailOrigin(to, from)
})

export default router
