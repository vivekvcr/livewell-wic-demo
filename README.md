# Live Well WIC Training — sales demo

A simplified, Live Well–branded version of the BrushArt WIC Training portal for sales demos.
It runs free in any browser through WordPress Playground, with nothing to install:

**Demo link:** https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/vivekvcr/livewell-wic-demo/main/config/blueprint.json

The demo opens signed in as a sample learner (Sam Rivera, Riverside Clinic). Every visitor
gets a private copy that lives only in their own browser tab; nothing is shared or saved,
and reloading the link starts fresh. The first load takes about a minute.

## What is in it

| Folder | What it is | Changed? |
|---|---|---|
| `wordpress/plugins/wic-training-platform` | The full training platform | No — the same copy as in ND-Doc -final |
| `wordpress/plugins/wic-demo-content` | Sample people, clinics and courses | No |
| `wordpress/themes/brushart-wic-theme` | The BrushArt site theme | No (used as the parent theme) |
| `wordpress/plugins/livewell-sales-demo` | **New.** Simplified menu, Live Well brand, redesigned screens, example lesson | New |
| `wordpress/themes/livewell-wic-theme` | **New.** Live Well header, footer and front page (child theme) | New |
| `config/blueprint.json` | Tells Playground how to build the demo | New |

Turning off the two new pieces gives back the full portal exactly as it was.

## What changed for the demo (BrushArt's notes, 3 Dec 2026)

- **My Learning:** Home, Training videos, My Lessons (was My training), Certificates, Forms,
  My notes, Performance Review (was Competencies), Outside training.
- **Resources:** News, Ready messages.
- Removed from the menu: Refreshers, Course catalogue, My transcript, Sessions, Refresher clips,
  WIC food lists, Library, Reference tables, Accessible formats, Help, and every team, agency and
  authoring page (the demo is learner-only).
- Redesigned: Home, My Lessons, Certificates, Forms (and signing), Ready messages.
- Example lesson: *Prenatal Nutrition: Healthy Eating and Supplements* — AZ WIC Prenatal Nutrition
  Module 2 rebuilt as 11 interactive slides with the original narration.

## Updating the demo

Edit files here, then run `push-to-github.ps1` again. The demo link always uses the latest push.
