import React from 'react';
import { createRoot } from 'react-dom/client';
import axios from 'axios';

window.React = React;
window.createRoot = createRoot;
window.axios = axios;
axios.defaults.headers.common['X-CSRF-TOKEN'] = document.querySelector('meta[name="csrf-token"]').content;
