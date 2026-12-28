import '../css/app.css';
import '../css/dashboard.css';
import '../css/dashboard-motion.css';
import '../css/notifications.css';
import './bootstrap';
import { initializeConnectWidget } from './connect-widget';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.tsx`,
            import.meta.glob('./Pages/**/*.tsx'),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(<App {...props} />);
        initializeConnectWidget(props.initialPage.props);
    },
    progress: {
        color: '#235a7c',
    },
});
