## Theme Basics

This is the default front-end theme for Mukurtu CMS. It is a standalone theme (`base theme: false`), not a base theme. To customize it, make a sub-theme. See [Sub-themes](#sub-themes).

This theme uses a single directory component structure, which is based on how the components (or elements) of the site are organized. Each component receives its own directory, which contains any relevant template, Sass, or JavaScript files the component may utilize.

In addition to single directory components, the theme also borrows from the [SMACSS](https://smacss.com/) concept when organizing the components within the `components` directory. Components are organized by size, and range from base elements (colors, variables, etc) to template-level elements (full content types).

The components build upon each other and combine from smallest (00-base) to largest (04-template).

In addition to the `components` directory, the theme also includes a `templates` directory. This is where Drupal-specific templates, such as `page.html.twig`, live.

## Assets Compiling

The theme is compiled with Gulp and includes globbing for support of partials. For more information on how the compilation is working check the [gulpfile.js](gulpfile.js).

### Running the build process

At this stage in the theming, you will need to have `gulp-cli`  and `sass` installed on your system globally. To do this, run the following command from your Terminal:

`npm install --global gulp-cli`

`npm install -g sass`

From within the `mukurtu_v4` theme directory, run `npm install`. This will ensure that all of the necessary theme dependencies are installed.

Once this is complete, you should be able to run the following two commands:

- `gulp sass`: run this any time you need to manually compile Sass.
- `gulp watch`: once this command is running, Gulp will watch for any changes to Sass files in the theme, and will automatically compile all changes while it is running.

_Note: if `gulp-watch` isn't tracking your changes, you may need to run `gulp-sass` once before running your `gulp-watch` command._

## Bundled Libraries

A few libraries are bundled with the theme. These are:

- [GLightbox](https://github.com/biati-digital/glightbox): For lightbox functionality.
- [splide](https://github.com/Splidejs/splide): For carousel functionality.

The library files are bundled in the repository in `themes/mukurtu_v4/libraries`. These files are copied on every `gulp` run, but they can also be refreshed manually using `gulp copyLibraries` to copy the library files from node_modules to the libraries folder.

## Configuration

The theme ships no configuration of its own. Display modes, image styles, and other site configuration live in the `config/install` directories of the install profile and its modules, for example `modules/mukurtu_core/config/install`. To change shipped configuration, edit the file in the module that owns it. Existing sites also need an update hook; see `docs/update-hooks.md`.

## Styles

Currently, the `css` directory must be pushed up to the repo for the styles to be applied to the live site. When making changes locally, be sure to run `gulp sass` (to build the styles), or `gulp watch` (while developing) to ensure changes are captured. When done, commit all of your changes, including scss, css, templates, or configuration.

## Layout

The layout has been created with CSS Grid. The initialization can be found in `components/00-base/layout/_layout.scss`.

To use the grid, apply one of the grid mixins to your container class, then add each element within your container (your grid items) to the grid as needed.

There are two main grid mixins used in the theme currently:

- `layout--full-width-grid`
- `layout--full-width-grid-no-padding`

Full Width Grid can be applied to most content, and includes left and right padding. The grid itself starts after the left padding, and ends before the right padding. An example of this would be the body section of a page, for instance.

Full Width Grid No Padding is for areas you need 'full bleed' or would like your content to run the full width of the page regardless of viewport size. And example of this would be the hero image/text on a page, the breacrumbs, menus, etc.

If you need something to be full bleed, but also need its contents to adhere to the grid with padding, you can use `layout--full-width-grid-no-padding` on the container, then use `layout--full-width-grid` on an additional wrapper around your grid items.

## Breakpoints and Media Queries

This theme uses the [`include-media` library](https://eduardoboucas.github.io/include-media/), which is imported directly into the theme, and can be used in your .scss files without any additional configuration.

To use `include-media`, you can use the following syntax to wrap your styles:

```scss
@include media('<breakpoint>') {<styles go here>}
```

Example:

```scss
@include media('>=md') {color: var(--brand-text-color);}
```

This theme adheres to a specific set of breakpoints, which can be used in these media queries to control your styles. To find the available breakpoints, you can find the following file from the root of the theme:

```
components/00-base/breakpoints/_breakpoints.scss
```

## Icons

The icons used on the site can be found in the `images` folder of the theme. They will have .svg file extensions.

When adding an icon, it's important to do it directly in the template file using the following format:

```twig
{% include active_theme_path() ~ '/images/name_of_icon.svg' %}
```

This ensures that the color palette controls found in the Configuration page of the site can update the color of the icons when a new palette is switched.

Icons should NOT be added as `background` in CSS, or as `before` or `after` elements as the color of these can't be controlled with CSS and therefore won't be updated when the palette is switched.

While you should have all of the icons necessary for theme development in the `images` folder already, if you are needing additional icons for your work, I would recommend [Phosphor icons](https://phosphoricons.com/) as they are open source. There is a wide selection of icons to choose from, and the quality matches that of any paid icon suite.

## Font

The main font on the site is [BC Sans](https://www2.gov.bc.ca/gov/content/governments/services-for-government/policies-procedures/bc-visual-identity/bc-sans), which was selected for its wide support of Indigenous languages. If newer versions of the font become available and you'd like to add them to the theme, simply download the appropriate font files (WOFF and WOFF2 generally) to the `fonts` folder in the theme, and update the relative path in `components/00-base/typography/_fonts.scss` as needed.

If a serif font is ever required, I would recommend checking out [First Nations Unicode Font](https://fnel.arts.ubc.ca/resources/font/#:~:text=The%20First%20Nations%20Unicode%20Font,First%20Nations%20Unicode%20Font%20%5BFNuni_v2.), which seems similar to BC Sans in its support of Indigenous languages.

Various font characteristics have been defined as variables in the theme to help prevent duplication and enforce consistency. These characteristics range from `font-size` and `font-weight`, to `line-height` and `letter-spacing`. From the root of the theme, these can be found at `components/00-base/typography/_type-settings.scss`.

You can use these variables like any of the others, by wrapping the `var()` function around the variable in the attribute you are setting.

Example:

```css
p { font-size: var(--font-size-base); }
```

## Spacing

In addition to layout, color, and font variables, the theme includes `rem` based spacing variables that can be used for padding, margins, gaps, and anything else spacing might be useful for. It should encompass most - if not all - of what you need, as the site is based on a `16px` font base, and all values multiple/divide nicely with the number 16.

These values can be used in the same way other variables are used on the site. From the root of the theme, you can find these at `components/00-base/spacing/_spacing.scss`.

## Twig Templates

This project includes the [Twig Tweak module](https://www.drupal.org/project/twig_tweak), which make it so a number of additional Twig filters are available for use in Twig templates. You can see an example of this by looking at `drupal_block` within the `mukurt-browse.html.twig` file.

There are many other options available, which can be found on the [Cheat Sheet](https://git.drupalcode.org/project/twig_tweak/-/blob/3.x/docs/cheat-sheet.md).

When theming a new content type, it's usually helpful to create a Twig template for the content type, and any block/field/section that might need custom properties (like classes and ids) added to its elements, or its data moved around.

The Collection and Digital Heritage portions of the site are good examples of this, as they have templates for various display modes, contexts, and more.

## Design Settings

The Mukurtu Design module (`modules/mukurtu_design`) provides a settings form for this theme. To open it, go to the **Look and feel** section of the Mukurtu dashboard and click **Design settings**, or go to `/admin/config/design-settings`.

The form sets:

- **Palette:** Red and bone (the default on new sites), Blue and gold, or Custom. With Custom, you choose six brand colors, and the form warns you if any of them fail WCAG contrast checks.
- **Page background:** an optional background image, with light or dark text.
- **Header background:** an optional header image, with light or dark text.

The shipped palettes are `components/00-base/palettes/red-bone.scss` and `blue-gold.scss`. They set the `--brand-*` custom properties that the rest of the theme reads. The Custom palette writes the same properties to `public://mukurtu-design/custom-palette.css`.

## Sub-themes

You can make a sub-theme of this theme to add your own templates and styles. Mukurtu updates replace this theme's files, so make your changes in a sub-theme instead of editing this theme.

To make a sub-theme:

1. In `web/themes/custom`, create a folder named after your theme's machine name, such as `my_theme`.
2. In that folder, create `my_theme.info.yml`:

   ```yaml
   name: 'My theme'
   type: theme
   base theme: mukurtu_v4
   core_version_requirement: ^11
   regions:
     user_menu: 'User menu'
     header: 'Header'
     breadcrumb: 'Breadcrumb'
     highlighted: 'Highlighted'
     help: 'Help'
     page_title: 'Page Title'
     sidebar_first: 'Left sidebar'
     content: 'Content'
     sidebar_second: 'Right sidebar'
     footer: 'Footer'
   ```

   Copy the `regions` list from `mukurtu_v4.info.yml`. Sub-themes don't inherit regions, so if you leave them out, blocks placed in those regions don't appear.
3. Go to **Appearance**, find your theme, and click **Install and set as default**.
4. In your theme's settings, upload your logo again. Each theme has its own logo and favicon, so your sub-theme doesn't use the ones set for Mukurtu's theme. The palette and backgrounds in **Design settings** apply to your sub-theme too.

When you install your sub-theme, Drupal copies Mukurtu's blocks to it, and the copies use Mukurtu's block templates. To change one, copy the template to your theme's `templates` folder and rename it to match your block. For example, rename `block--mukurtu-v4-main-menu.html.twig` to `block--my-theme-main-menu.html.twig`.
