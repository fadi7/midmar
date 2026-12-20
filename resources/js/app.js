import { createApp } from 'vue';
import Archive from './Archive.vue';
import VerifyDocument from './VerifyDocument.vue';

const root = document.querySelector('#archive');
const path = root.dataset.verificationPath;
const siteUrl = root.dataset.siteUrl ?? '';
if (path) {
    createApp(VerifyDocument, { path, siteUrl }).mount(root);
} else {
    createApp(Archive, { authenticated: root.dataset.authenticated === '1', siteUrl }).mount(root);
}
