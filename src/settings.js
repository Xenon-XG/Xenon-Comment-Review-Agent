import { createRoot } from '@wordpress/element';
import App from './components/App';
import './styles/admin.css';

const root = document.getElementById('xcra-root');
if (root) {
    createRoot(root).render(<App />);
}
