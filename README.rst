.. _nr_image_optimize:

=========================
NrImageOptimize Extension
=========================

The `NrImageOptimize` extension is a TYPO3 extension designed to optimize images and generate responsive image sets.
It provides various ViewHelpers to facilitate image optimization and responsive image handling.

Version 0.1.x is for TYPO3 11. Version 1.x is for TYPO3 12, and version 2.x is for TYPO3 13 and 14.

Features
========

- **Image Optimization**: Automatically optimizes images for better performance.
- **Responsive Image Sets**: Generates responsive image sets using the `SourceSetViewHelper`.
- **Lazy Loading**: Supports lazy loading of images to improve page load times.
- **Customizable**: Allows customization of image processing parameters.

Installation
============

1. Add the extension to your TYPO3 installation using Composer:

   .. code-block:: bash

      composer require netresearch/nr_image_optimize

2. Activate the extension in the TYPO3 Extension Manager.

Usage
=====

ViewHelpers
-----------

The extension provides several ViewHelpers to optimize and handle images:

- **SourceSetViewHelper**: Generates responsive image sets.

Signed variant URLs
-------------------

The processor under ``/processed/`` creates a variant only for a URL that carries
a ``sig`` parameter. The ``SourceSetViewHelper`` adds it to the ``/processed/`` URLs it renders.
The signature is derived from the TYPO3 encryption key, so changing the key
invalidates every signature and the page cache has to be flushed afterwards.
URLs that were rendered before the update and kept in the page cache have no
signature until then. A URL with a parent directory segment is refused, and so
are files of non-public Local FAL storages. A directory below the public path may be a
symlink to a shared location. Variants of files of non-public Local storages that an
earlier version wrote below ``public/processed/`` have to be deleted, because the
web server delivers existing files without asking TYPO3.

Example
-------

Here is an example of how to use the `SourceSetViewHelper` in your Fluid templates:

.. code-block:: html

    <div data-namespace-typo3-fluid="true"
        xmlns:nrio="http://typo3.org/ns/Netresearch/NrImageOptimize/ViewHelpers" >
        <nrio:sourceSet path="{f:uri.image(image: image, width: '960', height: '690', cropVariant: 'default')}"
                       width="960"
                       height="690"
                       alt="Image description"
                       class="image"
                       lazyload="1"
                       set="{480:{width: 160, height: 90}}
        />
    </div>


Source set configuration
------------------------

You can define differnt source sets for each media brakepoints by pass the information via the `set` attribute.

.. code-block:: html

    <div data-namespace-typo3-fluid="true"
        xmlns:nrio="http://typo3.org/ns/Netresearch/NrImageOptimize/ViewHelpers" >
        <nrio:sourceSet path="{f:uri.image(image: image, width: '960', height: '690', cropVariant: 'default')}"
                       <!-- other attributes -->
                       set="{
                            480:{width: 160, height: 90}
                            800:{width: 400, height: 300}
                       }
        />
    </div>

The first number represents the maximum width of the view port in pixel, the hight and the width defining the target image size for the picture.


Render-modes
------------
There are 2 render-modes available for the `SourceSetViewHelper` at the moment.

- **cover**: The default render-mode will resize the images so they cover the provided width and height fully.
- **fit**: The fit render-mode will resize the images so they fit into the provided width and height.

.. code-block:: html

    <div data-namespace-typo3-fluid="true"
        xmlns:nrio="http://typo3.org/ns/Netresearch/NrImageOptimize/ViewHelpers" >
        <nrio:sourceSet path="{f:uri.image(image: image, width: '960', height: '690', cropVariant: 'default')}"
                       width="960"
                       height="690"
                       <!-- other attributes -->
                       mode="fit"
        />
    </div>

Testing
=======

Unit tests are provided to ensure the functionality and the codestyle of the extension. To run the tests, use the following command:

.. code-block:: bash

   composer ci:test

Contributing
============

Contributions are welcome! Please submit your pull requests to the GitHub repository.
