# ArcMap samples for the survey maps (2026-11-23)

Screenshots the user sent of how ArcMap does it, for the next round of map changes (web, portal, desktop).
The requirements from the call are below the table; **all nine are built** on the web map, the KN-MLPP-SG portal and the
KLAES Survey Desktop (status at the bottom, 2026-11-24).

| File | What it shows |
| --- | --- |
| 01-draw-toolbar-text-menu.png | ArcMap **Draw** toolbar: Drawing menu, select arrow, shapes, the **Text** drop-down (Text, Splined Text, Label, Callout, Polygon Text, Rectangle Text, Circle Text), font, size, bold / italic / underline, text colour, fill, line colour, marker colour. |
| 02-text-placed.png | A text graphic just placed: "Text", selected, ready to type over. |
| 03-text-properties-after-double-click.png | Double-clicking the text opens **Properties**: tabs Text / Size and Position; the text box, Font, alignment (left / centre / right / full), Angle, Character Spacing, Leading, Change Symbol…; OK / Cancel / Apply. |
| 04-text-right-click-menu.png | Right-clicking the text: Zoom to Selected Elements, Cut / Copy / Delete, Convert To Graphics, Group / Ungroup, Graphic Operations, Order, Nudge, Align, Distribute, Rotate or Flip, Properties… |
| 05-layers-menu-convert-graphics-to-features.png | The Layers (data frame) right-click menu with **Convert Graphics To Features…** circled; also Convert Features to Graphics, Labeling, Reference Scale, Add Data, New Group Layer. |
| 06-convert-graphics-to-features-dialog.png | **Convert Graphics To Features** dialog: Convert (Text graphics), Reference Scale (1:174), Selected graphics only (1 selected), include point / line / polygon graphics in the annotation class; coordinate system from the data frame / a layer's source data (KNML_03680) / the feature dataset / the annotation groups; Output annotation feature class `<Choose a geodatabase for annotation>\Converted_Graphics` with a folder button; Automatically delete graphics after conversion. |
| 07-draw-toolbar-shapes-menu.png | Draw toolbar shapes drop-down: Rectangle, Polygon, Circle, Ellipse, Line, Curve, FreeHand, Marker. |
| 08-attribute-table-row-right-click.png | Right-clicking a row in the attribute table (KNML_03680: OID, Shape, Name, Shape_Length): Flash, Zoom To, Pan To, Go To Page, Identify…, Select/Unselect, Open Attachment Manager…, Zoom To / Clear / Copy / Delete Selected, Zoom To / Unselect / Reselect / Delete Highlighted. |
| 09-attribute-table-options-menu.png | The attribute table's Table Options menu: Find and Replace…, Select By Attributes…, Clear Selection, Switch Selection, Select All, Add Field…, Turn All Fields On, Show Field Aliases, Arrange Tables, Restore Default Column Widths / Field Order, Joins and Relates, Related Tables, Create Graph…, Add Table to Layout, Reload Cache, Print…, Reports, Export…, Appearance… |
| 10-catalog-direct-geodatabase-path.png | "Direct geodatabase path": ArcCatalog with Location `D:\Kano 2024\GIS\Data\BatchB9.gdb`, a list of .gdb files (Batch_B7 … BatchB9), BatchB9.gdb opened showing Access_Roads and Converted_Graphics. |
| 11-catalog-path-to-feature-dataset.png | "Geodatabase path to the DATASET (inside the geodatabase)": Catalog Location `…no 2024\GIS\Data\ORIGINAL GEOMETRY.gdb\Dataset`, the .gdb list, ORIGINAL GEOMETRY.gdb opened showing its feature dataset **Dataset**. |
| 12-delete-tool-show-properties-first.png | Our map toolbar's **Delete** (bin) circled. Rules written under it: **the feature or graphic's property pop-up must be displayed before any feature or graphic is deleted from the map**, and **ANY of the Reference Layers CAN NOT BE DELETED FROM THE MAP but can be removed from the ToC**. |
| 13-our-display-panel-needs-scale-range.png | Our layer panel (Beacons: Colour, Point size, Shown %, "For this map only; not saved"). Note: **"this our layer property should also include scale range"**. |
| 14-arcmap-layer-properties-general-scale-range.png | The example: ArcMap **Layer Properties › General**: Layer Name + Visible, Description, Credits, **Scale Range** (Show layer at all scales / Don't show layer when zoomed: Out beyond (minimum scale), In beyond (maximum scale)); tabs General, Source, Selection, Display, Symbology, Fields, Definition Query, Labels, Joins & Relates, Time, HTML Popup. |
| 15-arcmap-layer-properties-fields-tab.png | ArcMap **Layer Properties › Fields**: "Choose which fields will be visible" (ticks: OID, Shape, Name, Shape_Length, Shape_Area), move up / down, Options; the clicked field's Appearance (Alias, Highlight) and Field Details (Data Type, Name, Allow NULL Values). |
| 16-arcmap-layer-properties-symbology.png | Layer Properties › **Symbology**: Show Features › Single symbol (also Categories, Quantities, Charts, Multiple Attributes), Symbol, Advanced, Legend label + Description, Import… |
| 17-arcmap-layer-properties-labels.png | Layer Properties › **Labels**: Label features in this layer, Method, Label Field + Expression…, Text Symbol (font, size, colour, B/I/U, Symbol…), Placement Properties…, Scale Range…, Label Styles… |
| 18-arcmap-layer-properties-joins-relates.png | Layer Properties › **Joins & Relates**: Joins and Relates lists with Add / Remove / Remove All and Properties. |
| 19-arcmap-layer-properties-source.png | Layer Properties › **Source**: Extent (Top / Left / Right / Bottom in metres) and Data Source (File Geodatabase Feature Class, `D:\Kano 2024\GIS\Data\BatchB9.gdb`, KNML_03680, Simple, Polygon, Z / M values, Minna_UTM_Zone_32N, Transverse_Mercator), Set Data Source… |
| 20-arccatalog-data-management.png | ArcCatalog: Catalog Tree (folders, .gdb, feature datasets, .shp, .dwg, .mxd), Location bar, Contents / Preview / Description. "Let us create a catalog like this for data management: the layers and database connections etc." |
| (inline only, not saved as a file) | Our map with an access road drawn; ToC "This plan › Map graphics" circled showing "Nothing on the map yet". "This Map Graphics doesn't enter the Map Graphics layer on the ToC. Plus let's create a separate layer for **Text Features**." |
| What are representations.docx | ArcGIS 10.8 help on **representations**: symbol rules stored with the feature class (RuleID field + Override BLOB), per-feature overrides (property and shape), free representations, geometric effects; created from a symbolized layer or on the feature class. |

## Requirements from the call (Recording 88, Kunle, 2026-11-23)

1. **Graphics and features are separate.** The draw tools today put a line, a polygon and the access road together in "Drawn shapes": wrong. Two places:
   - **Graphics** (Draw toolbar, ArcMap 01, 07): Rectangle, Polygon, Circle, Ellipse, Line, Curve, FreeHand, Marker; Text, Splined Text, Label, Callout, Polygon / Rectangle / Circle Text; font, size, B / I / U, colours. They go into the **Map graphics** layer in the ToC (today they don't: it says "Nothing on the map yet"). Double-click = Properties (03); right-click = the graphic menu (04).
   - **Features**: Point / Line / Polygon (and Access road) must first ask which feature class (layer) the shape goes into: an existing layer of that type or a new one. A new layer appears in the ToC under Feature layers at once. Never a line and a polygon in one layer.
   - A separate **Text Features** layer (annotation). Kunle then said "Call it 'Map Annotations'": renamed in the Layers panel on 2026-11-24 (layer key still `gtext`).
2. **Convert Graphics To Features** (05, 06): selected graphics only, reference scale, coordinate system, output feature class in a geodatabase (browse), delete graphics after.
3. **Edit mode.** Delete stays greyed out until the layer is in edit mode and a shape is selected. The shape's properties pop-up shows before any feature or graphic is deleted (12). **Reference layers can never be deleted from the map**, only removed from the ToC.
4. **Right-click a feature on the map** for a menu (as for graphics, 04); Kunle said "add access road" there (to confirm).
5. **Attribute table menus**: right-click a row (08) and the Table Options menu (09).
6. **Layer Properties as ArcMap**: General with **Scale Range** (13, 14), Source (19), Symbology (16), Fields (15), Labels (17); Joins & Relates (18) later.
7. **Save to a geodatabase by its path**, and **into a feature dataset inside it** by browsing to the dataset (10, 11). GDAL 3.12 here writes into a feature dataset and creates it when missing (layer option FEATURE_DATASET; tested 2026-11-23).
8. **Catalog** window for data management: folders, geodatabases, feature datasets, layers, database connections (20).
9. **Representations** (docx): symbol rules kept with the feature class, per-feature overrides; the access road (double lines + label between) is the case in point.

## Status (2026-11-24)

Built on the web maps (Digital Plotting, Plan Check, Digital Map; `public/js/survey-plan-check.js`), the KN-MLPP-SG
portal (same script, portal routes) and the desktop (0.3.0 graphics + editing; 0.3.1 the rest; 0.3.2 the Layers panel
order). Nothing is committed to git yet.

| # | Requirement | Status |
| --- | --- | --- |
| 1 | Graphics apart from features | Done. FEATURES toolbar (Point, Line, Polygon, Access road) asks which layer first, or "+ New layer…"; DRAW toolbar (Rectangle, Polygon, Circle, Ellipse, Line, Curve, FreeHand, Marker, Text, Arrow, North) goes into **Map graphics**; text into its own **Text features** layer. Double-click = Properties (Text / Symbol, Size and Position); right-click = Zoom, Copy, Delete, Order, Nudge, Rotate, Properties. Splined / Callout / Polygon text not built. |
| 2 | Convert Graphics To Features | Done. Selected only, reference scale, existing layer or a new one saved where you choose (server, Shapefile, .gdb / feature dataset); text keeps text, font size, angle, colour, reference scale; delete after. |
| 3 | Edit mode | Done. Start / Stop Editing per layer; Delete greyed out until editing and a shape is selected; properties shown before any delete; reference layers only removed from the ToC ("Put back a removed layer" on the group). |
| 4 | Right-click a feature | Done. Identify, Flash, Zoom / Pan To, Select, Attributes, Representation overrides, **Add access road**, Open Attribute Table, Delete (editing only), Layer Properties. On the plan's plot: Add access road (tick the sides). |
| 5 | Attribute table menus | Done. Row menu (Flash, Zoom / Pan To, Identify, Select/Unselect, Zoom To / Clear / Copy / Delete Selected); Table Options (Find, Select By Attributes, Clear / Switch Selection, Select All, Add Field, Show Field Aliases, Export CSV, Print / Copy on the web, Reload). |
| 6 | Layer Properties | Done: General + Scale Range, Source, Display (transparency), Symbology (single / categories), Fields (shown, order, aliases), Labels (web; the desktop map has no label fonts). **Kept in KLAES per person** (`survey_map_layer_settings`), owner can set a layer default for everyone (`survey_feature_layers.display`). Joins & Relates not built. |
| 7 | Save to by path / feature dataset | Done. Full path; new .gdb in a folder or an existing .gdb; feature dataset chosen or typed (GDAL makes it). Web uses the browser's folder access (Edge / Chrome, https). |
| 8 | Catalog | Done. KLAES (layers, plotting layers, domains), Kano GIS, layers on this computer, Folder Connections → folders, .gdb, feature datasets, classes, shapefiles; Contents / Preview / Description; Add to map, New feature class here. |
| 9 | Representations | Done. Rules kept with the layer (`survey_feature_layers.representation`), RuleID + Override fields, templates (access road, major road, boundary, parcel, beacon), per-feature overrides, "give features this rule". |

Also from the same round:

- **Layers panel order** (Kunle's arrow on his ToC screenshot): Text features and Map graphics now sit above Polygon (plot),
  so graphics draw over the plot. The order a person drags is kept in KLAES (key `_toc` on web / portal, `_toc_desktop` on
  the desktop) and comes back next time; "Restore the default order" on every group's menu.
- **e-Charting as a tab** (2026-11-24): Cadastral charting entries (D&C Final Charting, Cadastral Information 1st Charting,
  Cadastral Report 1st / 2nd Charting) open a card: Files | e-Charting (map). Only the entry used lights in the sidebar.

Migrations run: `2026_11_24_090000` (representation), `2026_11_24_120000` (map layer settings + display).
