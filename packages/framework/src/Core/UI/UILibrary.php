<?php

declare(strict_types=1);

namespace CoreCommerce\Core\UI;

class UILibrary
{
    private string $theme = 'default';

    public function button(string $text, string $type = 'primary', array $attributes = []): string
    {
        $classes = $this->getButtonClasses($type);
        $attrString = $this->buildAttributes($attributes);

        return sprintf(
            '<button class="%s"%s>%s</button>',
            $classes,
            $attrString,
            htmlspecialchars((string) $text)
        );
    }

    public function linkButton(string $text, string $url, string $type = 'primary', array $attributes = []): string
    {
        $classes = $this->getButtonClasses($type);
        $attributes['href'] = $url;
        $attrString = $this->buildAttributes($attributes);

        return sprintf(
            '<a class="%s"%s>%s</a>',
            $classes,
            $attrString,
            htmlspecialchars((string) $text)
        );
    }

    private function getButtonClasses(string $type): string
    {
        $baseClasses = 'px-4 py-2 rounded font-medium transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-offset-2';

        $typeClasses = [
            'primary' => 'bg-blue-600 text-white hover:bg-blue-700 focus:ring-blue-500',
            'secondary' => 'bg-gray-200 text-gray-800 hover:bg-gray-300 focus:ring-gray-500',
            'success' => 'bg-green-600 text-white hover:bg-green-700 focus:ring-green-500',
            'danger' => 'bg-red-600 text-white hover:bg-red-700 focus:ring-red-500',
            'warning' => 'bg-yellow-500 text-white hover:bg-yellow-600 focus:ring-yellow-500',
            'info' => 'bg-cyan-500 text-white hover:bg-cyan-600 focus:ring-cyan-500',
        ];

        return $baseClasses . ' ' . ($typeClasses[$type] ?? $typeClasses['primary']);
    }

    public function input(string $name, string $type = 'text', mixed $value = '', array $attributes = []): string
    {
        $classes = $this->getInputClasses();
        $attributes['type'] = $type;
        $attributes['name'] = $name;
        $attributes['value'] = $value;
        $attrString = $this->buildAttributes($attributes);

        return sprintf('<input class="%s"%s>', $classes, $attrString);
    }

    public function textarea(string $name, string $value = '', array $attributes = []): string
    {
        $classes = $this->getInputClasses();
        $attributes['name'] = $name;
        $attrString = $this->buildAttributes($attributes);

        return sprintf(
            '<textarea class="%s"%s>%s</textarea>',
            $classes,
            $attrString,
            htmlspecialchars((string) $value)
        );
    }

    public function select(string $name, array $options, mixed $selected = null, array $attributes = []): string
    {
        $classes = $this->getInputClasses();
        $attributes['name'] = $name;
        $attrString = $this->buildAttributes($attributes);

        $optionsHtml = '';
        foreach ($options as $value => $label) {
            $isSelected = $value == $selected ? ' selected' : '';
            $optionsHtml .= sprintf(
                '<option value="%s"%s>%s</option>',
                htmlspecialchars((string) $value),
                $isSelected,
                htmlspecialchars((string) $label)
            );
        }

        return sprintf('<select class="%s"%s>%s</select>', $classes, $attrString, $optionsHtml);
    }

    private function getInputClasses(): string
    {
        return 'w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500';
    }

    public function label(string $text, string $for = null, array $attributes = []): string
    {
        $classes = 'block text-sm font-medium text-gray-700 mb-1';
        $attributes['class'] = $classes . ' ' . ($attributes['class'] ?? '');

        if ($for !== null) {
            $attributes['for'] = $for;
        }

        $attrString = $this->buildAttributes($attributes);

        return sprintf('<label%s>%s</label>', $attrString, htmlspecialchars((string) $text));
    }

    public function card(string $content, string $title = null, array $attributes = []): string
    {
        $classes = 'bg-white rounded-lg shadow-md p-6';
        $attributes['class'] = $classes . ' ' . ($attributes['class'] ?? '');
        $attrString = $this->buildAttributes($attributes);

        $html = sprintf('<div%s>', $attrString);

        if ($title !== null) {
            $html .= sprintf('<h2 class="text-xl font-bold text-gray-800 mb-4">%s</h2>', htmlspecialchars((string) $title));
        }

        $html .= $content;
        $html .= '</div>';

        return $html;
    }

    public function alert(string $message, string $type = 'info'): string
    {
        $classes = $this->getAlertClasses($type);

        return sprintf(
            '<div class="%s">%s</div>',
            $classes,
            htmlspecialchars((string) $message)
        );
    }

    private function getAlertClasses(string $type): string
    {
        $baseClasses = 'p-4 rounded-md mb-4';

        $typeClasses = [
            'info' => 'bg-blue-100 text-blue-700 border border-blue-200',
            'success' => 'bg-green-100 text-green-700 border border-green-200',
            'warning' => 'bg-yellow-100 text-yellow-700 border border-yellow-200',
            'danger' => 'bg-red-100 text-red-700 border border-red-200',
        ];

        return $baseClasses . ' ' . ($typeClasses[$type] ?? $typeClasses['info']);
    }

    public function table(array $headers, array $rows, array $attributes = []): string
    {
        $classes = 'w-full bg-white rounded-lg shadow-md overflow-hidden';
        $attributes['class'] = $classes . ' ' . ($attributes['class'] ?? '');
        $attrString = $this->buildAttributes($attributes);

        $html = sprintf('<table%s>', $attrString);

        $html .= '<thead class="bg-gray-50">';
        $html .= '<tr>';
        foreach ($headers as $header) {
            $html .= sprintf('<th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">%s</th>', htmlspecialchars((string) $header));
        }
        $html .= '</tr>';
        $html .= '</thead>';

        $html .= '<tbody class="divide-y divide-gray-200">';
        foreach ($rows as $row) {
            $html .= '<tr class="hover:bg-gray-50">';
            foreach ($row as $cell) {
                $html .= sprintf('<td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">%s</td>', $cell);
            }
            $html .= '</tr>';
        }
        $html .= '</tbody>';

        $html .= '</table>';

        return $html;
    }

    public function formGroup(string $label, string $input, string $error = null): string
    {
        $html = $this->label($label);
        $html .= $input;

        if ($error !== null) {
            $html .= sprintf('<p class="mt-1 text-sm text-red-600">%s</p>', htmlspecialchars((string) $error));
        }

        return $html;
    }

    public function modal(string $id, string $title, string $content, string $footer = null): string
    {
        return sprintf(
            '<div id="%s" class="fixed inset-0 bg-gray-600 bg-opacity-50 hidden items-center justify-center z-50">
                <div class="bg-white rounded-lg shadow-xl max-w-lg w-full mx-4">
                    <div class="flex justify-between items-center p-6 border-b">
                        <h3 class="text-lg font-semibold text-gray-900">%s</h3>
                        <button onclick="document.getElementById(\'%s\').classList.add(\'hidden\')" class="text-gray-400 hover:text-gray-600">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>
                    <div class="p-6">%s</div>
                    %s
                </div>
            </div>',
            $id,
            htmlspecialchars((string) $title),
            $id,
            $content,
            $footer !== null ? sprintf('<div class="p-6 border-t bg-gray-50 rounded-b-lg">%s</div>', $footer) : ''
        );
    }

    public function breadcrumb(array $items): string
    {
        $html = '<nav class="flex mb-4" aria-label="Breadcrumb">';
        $html .= '<ol class="inline-flex items-center space-x-1 md:space-x-3">';

        $count = count($items);
        foreach ($items as $index => $item) {
            $isLast = $index === $count - 1;

            if ($isLast) {
                $html .= sprintf(
                    '<li class="inline-flex items-center">
                        <span class="ml-1 text-sm font-medium text-gray-500 md:ml-2">%s</span>
                    </li>',
                    htmlspecialchars((string) $item['label'])
                );
            } else {
                $html .= sprintf(
                    '<li class="inline-flex items-center">
                        <a href="%s" class="ml-1 text-sm font-medium text-gray-700 hover:text-blue-600 md:ml-2">%s</a>
                        <svg class="w-4 h-4 ml-1 text-gray-400" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd"></path>
                        </svg>
                    </li>',
                    htmlspecialchars((string) $item['url']),
                    htmlspecialchars((string) $item['label'])
                );
            }
        }

        $html .= '</ol></nav>';

        return $html;
    }

    public function pagination(int $currentPage, int $totalPages, string $baseUrl): string
    {
        if ($totalPages <= 1) {
            return '';
        }

        $html = '<nav class="flex justify-center items-center space-x-2">';
        $html .= sprintf('<a href="%s?page=1" class="px-3 py-2 rounded-md bg-gray-200 hover:bg-gray-300 text-gray-700">First</a>', $baseUrl);

        if ($currentPage > 1) {
            $html .= sprintf('<a href="%s?page=%d" class="px-3 py-2 rounded-md bg-gray-200 hover:bg-gray-300 text-gray-700">Previous</a>', $baseUrl, $currentPage - 1);
        }

        $html .= sprintf('<span class="px-3 py-2 text-gray-700">Page %d of %d</span>', $currentPage, $totalPages);

        if ($currentPage < $totalPages) {
            $html .= sprintf('<a href="%s?page=%d" class="px-3 py-2 rounded-md bg-gray-200 hover:bg-gray-300 text-gray-700">Next</a>', $baseUrl, $currentPage + 1);
        }

        $html .= sprintf('<a href="%s?page=%d" class="px-3 py-2 rounded-md bg-gray-200 hover:bg-gray-300 text-gray-700">Last</a>', $baseUrl, $totalPages);
        $html .= '</nav>';

        return $html;
    }

    private function buildAttributes(array $attributes): string
    {
        $result = [];

        foreach ($attributes as $key => $value) {
            if (is_bool($value)) {
                if ($value) {
                    $result[] = htmlspecialchars((string) $key);
                }
            } else {
                $result[] = sprintf('%s="%s"', htmlspecialchars((string) $key), htmlspecialchars((string) $value));
            }
        }

        return implode(' ', $result);
    }

    public function setTheme(string $theme): void
    {
        $this->theme = $theme;
    }

    public function getTheme(): string
    {
        return $this->theme;
    }
}
