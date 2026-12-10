# Global UI Design System

Version: 1.0 (plugin build 3.6.1)

## Shared tokens
- Primary / sidebar navy: `#142B4A`
- Secondary / primary action: `#2878E5`
- Success: `#16A36A`
- Warning: `#F59E0B`
- Danger: `#DC3545`
- App background: `#F4F7FB`
- Cards: `#FFFFFF`
- Typography: Inter (Google Fonts, with system fallbacks)
- Layout: responsive admin interface

## Layout principle
The shared tokens, typography, controls, cards, tables and responsive behavior are consistent. Individual modules retain task-appropriate information architecture: analytics-focused dashboard, table-focused order management, configuration-focused settings, and module-specific workflows.

## Scope and compatibility
Styles are scoped to MN Business Suite admin wrappers. The WordPress global admin sidebar is intentionally not recolored; plugin-owned sidebars, when present, use the navy tokens. This avoids changing the rest of the WordPress administration UI.

This is a shared visual foundation. It does not claim that every module has been individually redesigned or visually acceptance-tested.
