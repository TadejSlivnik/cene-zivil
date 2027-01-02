---
name: Cene živil
description: A plain, quick, factual grocery price comparison, mostly used on a phone
colors:
  brand-red: "oklch(57.7% 0.245 27.325)"
  brand-red-deep: "oklch(50.5% 0.213 27.518)"
  red-tint: "oklch(97.1% 0.013 17.38)"
  red-border: "oklch(80.8% 0.114 19.571)"
  link-blue: "oklch(54.6% 0.245 262.881)"
  ink: "oklch(21% 0.034 264.665)"
  muted: "oklch(55.1% 0.027 264.364)"
  field-border: "oklch(87.2% 0.01 258.338)"
  line: "oklch(92.8% 0.006 264.531)"
  surface: "oklch(98.5% 0.002 247.839)"
  page: "#fff"
typography:
  headline:
    fontSize: "2.25rem"
    letterSpacing: "-0.025em"
  title:
    fontSize: "1.5rem"
    letterSpacing: "-0.025em"
  body:
    fontSize: "1.125rem"
  ui:
    fontSize: "0.875rem"
  meta:
    fontSize: "0.75rem"
rounded:
  lg: "8px"
  xl: "12px"
  dialog: "16px"
components:
  button-primary:
    backgroundColor: "{colors.brand-red}"
    textColor: "{colors.page}"
    rounded: "{rounded.lg}"
    height: "44px"
  button-primary-hover:
    backgroundColor: "{colors.brand-red-deep}"
  button-secondary:
    backgroundColor: "{colors.page}"
    textColor: "{colors.ink}"
    rounded: "{rounded.lg}"
    height: "44px"
  input:
    backgroundColor: "{colors.page}"
    textColor: "{colors.ink}"
    rounded: "{rounded.lg}"
    height: "44px"
---

# Design System: Cene živil

## Overview

Cene živil is a tool for comparing prices, mostly used on a phone. The mood is plain, quick and factual. The page stays white and quiet, so that products and prices stand out.

**Key Characteristics:**

- White pages, thin grey borders and small rounded corners.
- The system font at every size.
- Red for the brand, the main action, selected filters and price reductions.

## Colors

A white and grey page with one brand red, and blue for links in running text.

### Primary

- **Brand red** (`brand-red`): the logo, the search button, switched-on toggles, focus outlines of controls and reduced prices.
- **Deep red** (`brand-red-deep`): the hover of a red button, and red text on a light ground.
- **Red tint** and **red border** (`red-tint`, `red-border`): the ground and edge of a selected filter. The tint also backs the discount badge.

### Secondary

- **Link blue** (`link-blue`): underlined links in running text.

### Neutral

- **Ink** (`ink`): headings, product names and prices.
- **Muted** (`muted`): store names, hints, labels and the footer.
- **Field border** (`field-border`): the edge of inputs and of buttons beside them.
- **Line** (`line`): row dividers, list boxes and the footer's top edge.
- **Surface** (`surface`): the filter sidebar, notices and hover grounds.
- **Page** (`page`): the ground of every page.

## Typography

**Body Font:** the system sans-serif stack. The site downloads no font.

### Hierarchy

- **Headline** (400, 2.25rem, 3rem from 640px, tight tracking): the title of the legal and error pages.
- **Title** (400, 1.5rem, 1.875rem from 640px, tight tracking): section headings on those pages.
- **Body** (400, 1.125rem): running text, within a 65ch measure.
- **UI** (400 to 600, 0.875rem): controls, product names and supporting text. A product's main price is bold and 1.25rem or larger.
- **Meta** (0.75rem): store names, column labels and notes.

## Layout

The phone layout applies up to 650px (`max-wide`), and the wide layout from 651px (`wide`).

- The search page has a filter sidebar and a results column when wide. On a phone the filters open in a dialog.
- The results list switches from two-line rows to columns by its own width (640px), not the window's.
- The legal and error pages are one centred column with the logo on top. Paragraphs and lists are 16px apart.
- A list has a hanging indent (24px) and 8px between items.
- The footer is one centred line with "·" between items when wide. On a phone the copyright has its own row and the links wrap below it.

## Elevation & Depth

Surfaces are flat and are separated by borders and grey grounds. Only floating things cast a shadow: dialogs (`0 12px 32px rgb(0 0 0 / 0.16)`) and the search bar once it sticks to the top.

## Shapes

Small rounded corners: 8px on controls, 12px on the results list and the sort dialog, 16px on large dialogs. Borders are 1px. A search field and its button join into one shape.

## Components

### Buttons

- **Primary:** red ground, white semibold text, deeper red on hover, red focus outline with an offset.
- **Secondary:** white ground, grey border, pale grey on hover, red focus outline.
- **Selected filter:** red tint ground, red border and a check mark.
- A touch target is at least 44px high. Search fields and their buttons are 46px high when wide.

### Inputs / Fields

- White ground, grey border, red border and ring on focus.
- Text is 16px on a phone, so that the browser does not zoom in.
- A visible label sits above the field where there is room.

### Old price row

- Grey ground, grey text, normal-weight prices and an age label ("Cena izpred 4 mesecev").
- It keeps the size and place of a current row.

### Navigation

- There is no menu. The logo links home. The footer holds the legal links, grey and underlined.

## Do's and Don'ts

### Do:

- **Do** use the system font, thin grey borders and small rounded corners.
- **Do** keep red for the brand, the main action, selected filters and price reductions.
- **Do** use blue underlined links in running text, and grey underlined links in the footer.
- **Do** keep the label of a form field visible where there is room.
- **Do** show the age in words on every old price, so that grey is never the only sign.

### Don't:

- **Don't** break a link in the middle.
- **Don't** start a wrapped list line under its bullet.
- **Don't** use red on an old price.
- **Don't** add a control that needs JavaScript to a page that loads no scripts.
