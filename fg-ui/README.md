# heirgapr-ui - Lightweight UI Framework

A minimal, reusable UI component library with no dependencies. Provides utilities, components, and helpers for building modern web interfaces.

**Prefix:** `heirgapr-` (all classes, functions, and IDs use this namespace to avoid conflicts)

## Features

- **Modals** - Accessible modal dialogs
- **Tabs** - Lightweight tab system that works globally on the page
- **Toasts** - Non-blocking notification messages
- **Buttons** - Primary, secondary, danger, outline variants with sizes
- **Forms** - Styled input, select, textarea elements
- **Grid System** - Flexbox-based responsive grid with container queries
- **Utilities** - Spacing, text colors, display helpers

## Usage

### CSS
```html
<link rel="stylesheet" href="heirgapr-ui/heirgapr-ui.css">
```

### JavaScript
```html
<script src="heirgapr-ui/heirgapr-ui.js"></script>
```

Then access the UI API via `window.HeirloomUI`:

```javascript
// Show a toast notification
window.HeirloomUI.showToast('Hello, world!', {
  type: 'success',
  duration: 3000
});

// Open a modal
const modal = document.querySelector('#my-modal');
window.HeirloomUI.openModal(modal);

// Close a modal
window.HeirloomUI.closeModal(modal);
```

## Components

### Toasts
```javascript
window.HeirloomUI.showToast(message, options);
// Options: { type: 'info'|'success'|'warning'|'error', duration: milliseconds }
```

### Modals
Markup:
```html
<div class="heirloom-ui">
  <div class="modal" id="my-modal">
    <div class="modal-dialog">
      <div class="modal-content">
        <div class="modal-header">Modal Title</div>
        <div class="modal-body">Content here</div>
        <div class="modal-footer">
          <button class="btn btn-secondary" data-heirloom-dismiss="modal">Close</button>
          <button class="btn btn-primary">Save</button>
        </div>
      </div>
    </div>
  </div>
</div>
```

### Tabs
Markup:
```html
<div role="tablist">
  <button role="tab" data-heirloom-toggle="tab" data-heirloom-target="#tab1">Tab 1</button>
  <button role="tab" data-heirloom-toggle="tab" data-heirloom-target="#tab2">Tab 2</button>
</div>

<div id="tab1" role="tabpanel" data-heirloom-pane style="display:block;">Content 1</div>
<div id="tab2" role="tabpanel" data-heirloom-pane style="display:none;">Content 2</div>
```

### Buttons
```html
<button class="btn btn-primary">Primary</button>
<button class="btn btn-secondary">Secondary</button>
<button class="btn btn-danger">Danger</button>
<button class="btn btn-outline-primary">Outline Primary</button>

<!-- Sizes -->
<button class="btn btn-primary btn-sm">Small</button>
<button class="btn btn-primary btn-lg">Large</button>
```

### Utilities

#### Display
- `.heirgapr-hidden` - Hides an element with `display: none`

#### Text Colors
- `.text-danger` - Red (#dc3545)
- `.text-success` - Green (#198754)
- `.text-warning` - Amber (#ffc107)
- `.text-info` - Cyan (#0dcaf0)
- `.text-muted` - Gray (#6c757d)

#### Spacing
- `.me-auto` - Right margin auto (pushes element to left)

#### Grid System
```html
<div class="heirloom-ui">
  <div class="container">
    <div class="row g-3">
      <div class="col-12">Full width</div>
      <div class="col-md-6">Half width on tablet+</div>
      <div class="col-lg-3">Quarter width on desktop+</div>
    </div>
  </div>
</div>
```

## CSS Classes Reference

All classes use the `heirgapr-` prefix to avoid namespace collisions:

### Component Classes
- `.heirloom-ui` - Container for UI components (optional for many features)
- `.modal` - Modal container
- `.modal-dialog` - Modal dialog wrapper
- `.modal-content` - Modal content box
- `.modal-header`, `.modal-body`, `.modal-footer` - Modal sections
- `.btn` - Button base class
- `.btn-primary`, `.btn-secondary`, `.btn-danger` - Button variants
- `.btn-outline-primary`, `.btn-outline-secondary` - Outline variants
- `.btn-sm`, `.btn-lg` - Button sizes
- `.nav-tabs` - Tab navigation
- `.nav-link` - Tab link (add `.active` to mark selected)
- `.tab-content` - Tab content container
- `.tab-pane` - Tab panel (add `.show` and `.active` to display)

### Utility Classes
- `.heirgapr-hidden` - Hide element
- `.text-danger`, `.text-success`, `.text-warning`, `.text-info`, `.text-muted` - Text colors
- `.me-auto` - Margin right auto
- `.w-100` - Width 100%
- `.g-2`, `.g-3` - Grid gaps

## Browser Support

- Modern browsers (Chrome, Firefox, Safari, Edge)
- ES6+ support required
- CSS Grid and Flexbox support required

## License

Part of the Heirloom family photo archive system.
