import { Outlet, createRootRoute, createRoute, createRouter } from '@tanstack/react-router'
import { ImportPage } from './components/ImportPage'
import { UploadScreen } from './components/UploadScreen'

const rootRoute = createRootRoute({
  component: () => <Outlet />,
})

const indexRoute = createRoute({
  getParentRoute: () => rootRoute,
  path: '/',
  component: UploadScreen,
})

const importRoute = createRoute({
  getParentRoute: () => rootRoute,
  path: '/imports/$id',
  component: ImportPage,
})

const routeTree = rootRoute.addChildren([indexRoute, importRoute])

export const router = createRouter({ routeTree })

declare module '@tanstack/react-router' {
  interface Register {
    router: typeof router
  }
}
