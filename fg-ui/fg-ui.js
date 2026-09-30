(function () {
  'use strict';

  const UI = {
    root: document.querySelector('.heirloom-ui'),
    toastContainer: null,
    openModals: [],

    init() {
      // Always setup toast container even if root element doesn't exist
      this.setupToastContainer();
      
      // Always setup tabs (works everywhere on page, not just .heirloom-ui)
      this.setupTabs();
      
      // Only setup modals/toasts if .heirloom-ui container exists
      if (!this.root) return;
      this.setupModals();
      this.setupToasts();
    },

    /* ==================
       Toast Container Setup
       ================== */
    setupToastContainer() {
      this.toastContainer = document.querySelector('.heirloom-ui-toasts');
      if (!this.toastContainer) {
        this.toastContainer = document.createElement('div');
        this.toastContainer.className = 'heirloom-ui-toasts';
        document.body.appendChild(this.toastContainer);
      }
    },

    /* ==================
       Show Toast
       ================== */
    showToast(message, options = {}) {
      const {
        duration = 3000,
        type = 'info' // info, success, warning, error
      } = options;

      // Ensure toastContainer exists
      if (!this.toastContainer) {
        this.setupToastContainer();
      }

      const toast = document.createElement('div');
      toast.className = 'heirloom-ui toast';
      
      const body = document.createElement('div');
      body.className = 'toast-body';
      body.textContent = message;

      const closeBtn = document.createElement('button');
      closeBtn.className = 'toast-close';
      closeBtn.innerHTML = '×';
      closeBtn.type = 'button';
      closeBtn.onclick = () => this.hideToast(toast);

      toast.appendChild(body);
      toast.appendChild(closeBtn);
      this.toastContainer.appendChild(toast);

      // Trigger show animation
      setTimeout(() => toast.classList.add('show'), 10);

      // Auto hide
      if (duration > 0) {
        setTimeout(() => this.hideToast(toast), duration);
      }

      return toast;
    },

    hideToast(toast) {
      if (!toast) return;
      toast.classList.remove('show');
      toast.classList.add('hide');
      setTimeout(() => toast.remove(), 300);
    },

    /* ==================
       Modal Management
       ================== */
    setupModals() {
      // Open modal
      this.root.addEventListener('click', (e) => {
        const toggle = e.target.closest('[data-heirloom-toggle="modal"]');
        if (!toggle) return;

        const target = toggle.getAttribute('data-heirloom-target');
        const modal = this.root.querySelector(target);
        if (modal) this.openModal(modal);
      });

      // Close modal via dismiss button
      this.root.addEventListener('click', (e) => {
        const dismiss = e.target.closest('[data-heirloom-dismiss="modal"]');
        if (!dismiss) return;

        const modal = dismiss.closest('.modal');
        if (modal) this.closeModal(modal);
      });

      // Close modal via close button
      this.root.addEventListener('click', (e) => {
        if (e.target.classList.contains('btn-close')) {
          const modal = e.target.closest('.modal');
          if (modal) this.closeModal(modal);
        }
      });

      // Backdrop click to close
      this.root.addEventListener('click', (e) => {
        if (e.target.classList.contains('modal') && e.target === e.currentTarget) {
          this.closeModal(e.target);
        }
      });

      // ESC key to close topmost modal
      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && this.openModals.length > 0) {
          const topModal = this.openModals[this.openModals.length - 1];
          this.closeModal(topModal);
        }
      });
    },

    /* ==================
       Tab System
       ================== */
    setupTabs() {
      // Listen on document level for tab clicks (works inside and outside .heirloom-ui)
      document.addEventListener('click', (e) => {
        const tab = e.target.closest('[data-heirloom-toggle="tab"]');
        if (!tab) return;

        const target = tab.getAttribute('data-heirloom-target');
        const tabId = tab.getAttribute('id');
        this.openTab(tab, target);
        
        // Update URL fragment to remember tab state
        if (tabId) {
          // Extract section name from tab id (e.g., 'upload-tab' -> 'upload')
          const sectionName = tabId.replace('-tab', '');
          window.history.pushState(null, '', '#' + sectionName);
        }
      });
      
      // Restore tab from URL fragment on page load
      window.addEventListener('hashchange', () => this.activateTabFromHash());
      this.activateTabFromHash();
    },
    
    activateTabFromHash() {
      const hash = window.location.hash.slice(1); // Remove '#'
      if (!hash) return; // No hash, use default (first visible tab already set in PHP)
      
      const tabId = hash + '-tab'; // Convert 'upload' to 'upload-tab'
      const tabButton = document.getElementById(tabId);
      if (!tabButton) return; // Tab doesn't exist
      
      const target = tabButton.getAttribute('data-heirloom-target');
      this.openTab(tabButton, target);
    },

    openTab(tabButton, targetId) {
      // Find target in the document (works outside .heirloom-ui container)
      const target = document.querySelector(targetId);
      if (!target) return;

      // Get the tab group (parent container with tabs)
      const tabGroup = tabButton.closest('[role="tablist"]') || tabButton.parentElement;
      if (!tabGroup) return;

      // Hide all tabs in this group and remove active state
      const allTabs = tabGroup.querySelectorAll('[data-heirloom-toggle="tab"]');
      
      // Find all panes - look in the document for panels matching role="tabpanel"
      const allPanes = document.querySelectorAll('[role="tabpanel"][data-heirloom-pane]');

      allTabs.forEach(t => t.classList.remove('active'));
      allPanes.forEach(p => {
        p.classList.remove('show', 'active', 'fade');
        p.style.display = 'none';
      });

      // Activate selected tab and pane
      tabButton.classList.add('active');
      target.classList.add('show', 'active', 'fade');
      target.style.display = 'block';
    },

    openModal(modal) {
      if (!modal) return;
      modal.classList.add('show');
      this.openModals.push(modal);
      document.body.style.overflow = 'hidden';
    },

    closeModal(modal) {
      if (!modal) return;
      modal.classList.remove('show');
      this.openModals = this.openModals.filter(m => m !== modal);
      if (this.openModals.length === 0) {
        document.body.style.overflow = '';
      }
    },

    /* ==================
       Toast Triggers (Legacy)
       ================== */
    setupToasts() {
      this.root.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-heirloom-toast]');
        if (!trigger) return;

        const message = trigger.getAttribute('data-heirloom-toast');
        this.showToast(message);
      });
    }
  };

  // Initialize when DOM is ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => UI.init());
  } else {
    UI.init();
  }

  // Expose API globally for use in inline scripts
  window.HeirloomUI = UI;
})();
